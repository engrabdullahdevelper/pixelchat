
<?php
session_start();

header("Content-Type: application/json");

require_once "../../config/database.php";

function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

if (
    empty($_SESSION["authenticated"]) ||
    $_SESSION["authenticated"] !== true ||
    !in_array($_SESSION["role"] ?? "", ["sender", "receiver"], true)
) {
    respond(401, [
        "success" => false,
        "error" => "Unauthorized"
    ]);
}

$role = $_SESSION["role"];
$after = max(0, (int)($_GET["after"] ?? 0));

try {

    // MARK OTHER USER'S MESSAGES AS DELIVERED
    $update = $pdo->prepare("
        UPDATE messages
        SET status = 'delivered'
        WHERE conversation_id = 1
          AND sender_role != ?
          AND status = 'sent'
    ");

    $update->execute([$role]);

    // FETCH MESSAGES
    $sql = "
        SELECT
            m.id,
            m.sender_role,
            m.message,
            m.message_type,
            m.status,
            m.created_at,
            m.deleted_at,
            m.deleted_by,
            mf.id AS file_id,
            mf.original_filename,
            mf.file_size,
            mf.mime_type,
            mf.extension,
            mf.upload_status,
            (
                SELECT JSON_ARRAYAGG(
                    JSON_OBJECT(
                        'role', mr.user_role,
                        'emoji', mr.emoji
                    )
                )
                FROM message_reactions mr
                WHERE mr.message_id = m.id
            ) AS reactions
        FROM messages m
        LEFT JOIN media_files mf ON mf.message_id = m.id
        WHERE m.conversation_id = 1
    ";

    if ($after === 0) {

        $sql .= " ORDER BY m.id DESC LIMIT 50";

        $stmt = $pdo->query($sql);
        $messages = array_reverse($stmt->fetchAll());

    } else {

        $sql .= " AND m.id > ? ORDER BY m.id ASC LIMIT 100";

        $stmt = $pdo->prepare($sql);
        $stmt->execute([$after]);

        $messages = $stmt->fetchAll();
    }

    // FORMAT REACTIONS
    foreach ($messages as &$message) {

        $message["reactions"] = $message["reactions"]
            ? json_decode($message["reactions"], true)
            : [];
    }

    unset($message);

    respond(200, [
        "success" => true,
        "messages" => $messages
    ]);

} catch (PDOException $e) {

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Could not load messages"
    ]);
}
