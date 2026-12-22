
<?php
session_start();

header("Content-Type: application/json");

require_once "../../config/database.php";

function respond($status, $data) {
    http_response_code($status);
    echo json_encode($data);
    exit;
}

// Authentication and role validation
if (
    empty($_SESSION["authenticated"]) ||
    $_SESSION["authenticated"] !== true ||
    !in_array($_SESSION["role"] ?? "", ["sender", "receiver"], true)
) {
    respond(401, ["success" => false, "error" => "Unauthorized"]);
}

// POST-only request
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, ["success" => false, "error" => "Invalid request"]);
}

// CSRF validation
$csrf = $_POST["csrf_token"] ?? "";

if (
    !is_string($csrf) ||
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $csrf)
) {
    respond(403, ["success" => false, "error" => "Invalid security token"]);
}

// Validate inputs
$rawMessageId = $_POST["message_id"] ?? null;
$emoji = $_POST["emoji"] ?? "";

if (
    !is_string($rawMessageId) ||
    !ctype_digit($rawMessageId) ||
    (int)$rawMessageId < 1 ||
    !is_string($emoji)
) {
    respond(422, ["success" => false, "error" => "Invalid reaction"]);
}

$messageId = (int)$rawMessageId;

$allowedEmojis = ["👍", "❤️", "😂", "😮", "😢", "🙏"];

if (!in_array($emoji, $allowedEmojis, true)) {
    respond(422, ["success" => false, "error" => "Invalid reaction"]);
}

// Check message exists and is not deleted
$stmt = $pdo->prepare("
    SELECT id FROM messages
    WHERE id = ?
    AND conversation_id = 1
    AND deleted_at IS NULL
");

$stmt->execute([$messageId]);

if (!$stmt->fetch()) {
    respond(404, ["success" => false, "error" => "Message not found"]);
}

// Save or update reaction
$role = $_SESSION["role"];

$stmt = $pdo->prepare("
    INSERT INTO message_reactions (message_id, user_role, emoji)
    VALUES (?, ?, ?)
    ON DUPLICATE KEY UPDATE emoji = VALUES(emoji)
");

$stmt->execute([$messageId, $role, $emoji]);

respond(200, [
    "success" => true,
    "message" => "Reaction saved"
]);
