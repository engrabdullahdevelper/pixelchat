
<?php
session_start();

header("Content-Type: application/json");

require_once "../../config/database.php";
require_once "../../config/storage.php";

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
    respond(405, ["success" => false, "error" => "Method not allowed"]);
}

// CSRF validation
$token = $_SERVER["HTTP_X_CSRF_TOKEN"] ?? "";

if (
    !is_string($token) ||
    empty($_SESSION["csrf_token"]) ||
    !hash_equals($_SESSION["csrf_token"], $token)
) {
    respond(403, ["success" => false, "error" => "Invalid security token"]);
}

// Read JSON input
$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond(400, ["success" => false, "error" => "Invalid request"]);
}

// Validate filename
$filename = $data["filename"] ?? null;

if (
    !is_string($filename) ||
    trim($filename) === "" ||
    strlen($filename) > 255 ||
    preg_match('/[\x00-\x1F\x7F]/', $filename)
) {
    respond(422, ["success" => false, "error" => "Invalid filename"]);
}

$filename = basename(str_replace("\\", "/", trim($filename)));

if (
    $filename === "" ||
    $filename === "." ||
    $filename === ".."
) {
    respond(422, ["success" => false, "error" => "Invalid filename"]);
}

// Validate file size
$size = filter_var($data["size"] ?? null, FILTER_VALIDATE_INT);

if ($size === false || $size <= 0) {
    respond(422, ["success" => false, "error" => "Invalid file size"]);
}

// Chunk configuration
$chunkSize = 1048576; // 1 MB
$totalChunks = intdiv($size - 1, $chunkSize) + 1;

$uploadId = sprintf(
    "%s-%s-%s-%s-%s",
    bin2hex(random_bytes(4)),
    bin2hex(random_bytes(2)),
    bin2hex(random_bytes(2)),
    bin2hex(random_bytes(2)),
    bin2hex(random_bytes(6))
);

$storedFilename = bin2hex(random_bytes(24));
$role = $_SESSION["role"];

try {
    $pdo->beginTransaction();

    // Create message
    $messageStmt = $pdo->prepare(
        "INSERT INTO messages
        (conversation_id, sender_role, message, message_type)
        VALUES (1, ?, NULL, 'file')"
    );

    $messageStmt->execute([$role]);
    $messageId = (int)$pdo->lastInsertId();

    // Prepare storage path
    $finalPath = FILES_DIR . DIRECTORY_SEPARATOR . $storedFilename;

    // Create media record
    $fileStmt = $pdo->prepare(
        "INSERT INTO media_files
        (
            conversation_id,
            message_id,
            sender_role,
            original_filename,
            stored_filename,
            file_size,
            storage_path,
            upload_id,
            total_chunks,
            upload_status
        )
        VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, 'uploading')"
    );

    $fileStmt->execute([
        $messageId,
        $role,
        $filename,
        $storedFilename,
        $size,
        $finalPath,
        $uploadId,
        $totalChunks
    ]);

    $pdo->commit();

    respond(200, [
        "success" => true,
        "upload_id" => $uploadId,
        "message_id" => $messageId,
        "chunk_size" => $chunkSize,
        "total_chunks" => $totalChunks
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Could not initialize upload"
    ]);
}
