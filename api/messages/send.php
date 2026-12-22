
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
    $_SESSION["authenticated"] !== true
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

// CSRF VALIDATION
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

// VALIDATE MESSAGE
$data = json_decode(file_get_contents("php://input"), true) ?? [];

$role = $_SESSION["role"] ?? "";
$message = trim($data["message"] ?? "");

if (!in_array($role, ["sender", "receiver"], true)) {
    respond(403, [
        "success" => false,
        "error" => "Invalid user role"
    ]);
}

if ($message === "" || mb_strlen($message) > 5000) {
    respond(422, [
        "success" => false,
        "error" => "Message must contain 1 to 5000 characters"
    ]);
}

// SAVE MESSAGE WITH SENT STATUS
try {

    $stmt = $pdo->prepare("
        INSERT INTO messages (
            conversation_id,
            sender_role,
            message,
            message_type,
            status
        )
        VALUES (1, ?, ?, 'text', 'sent')
    ");

    $stmt->execute([$role, $message]);

    respond(200, [
        "success" => true,
        "id" => (int) $pdo->lastInsertId(),
        "status" => "sent"
    ]);

} catch (PDOException $e) {

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Message could not be saved"
    ]);
}
