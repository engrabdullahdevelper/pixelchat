
<?php
session_start();

header("Content-Type: application/json");

require_once "../../config/database.php";

function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// AUTHENTICATION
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

// REQUEST METHOD
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, [
        "success" => false,
        "error" => "Method not allowed"
    ]);
}

// CSRF CHECK
$token = $_SERVER["HTTP_X_CSRF_TOKEN"] ?? "";

if (
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $token)
) {
    respond(403, [
        "success" => false,
        "error" => "Invalid security token"
    ]);
}

// MARK OTHER USER'S MESSAGES AS READ
$role = $_SESSION["role"];

try {

    $stmt = $pdo->prepare("
        UPDATE messages
        SET status = 'read'
        WHERE conversation_id = 1
          AND sender_role != ?
          AND status IN ('sent', 'delivered')
          AND deleted_at IS NULL
    ");

    $stmt->execute([$role]);

    respond(200, [
        "success" => true,
        "message" => "Messages marked as read"
    ]);

} catch (PDOException $e) {

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Could not update read status"
    ]);
}
