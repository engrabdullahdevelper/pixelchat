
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
    respond(401, ["success" => false, "error" => "Unauthorized"]);
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, ["success" => false, "error" => "Invalid request"]);
}

$csrf = $_POST["csrf_token"] ?? "";

if (
     !is_string($csrf) ||
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $csrf)
) {
    respond(403, ["success" => false, "error" => "Invalid security token"]);
}

$messageId = filter_var($_POST["message_id"] ?? null, FILTER_VALIDATE_INT);

if (!$messageId) {
    respond(422, ["success" => false, "error" => "Invalid message ID"]);
}

$role = $_SESSION["role"];

$stmt = $pdo->prepare("
    UPDATE messages
    SET deleted_at = NOW(),
        deleted_by = ?
    WHERE id = ?
      AND conversation_id = 1
      AND sender_role = ?
      AND deleted_at IS NULL
");

$stmt->execute([$role, $messageId, $role]);

if ($stmt->rowCount() === 0) {
    respond(404, [
        "success" => false,
        "error" => "Message not found or cannot be deleted"
    ]);
}

respond(200, [
    "success" => true,
    "message" => "Message deleted successfully"
]);
