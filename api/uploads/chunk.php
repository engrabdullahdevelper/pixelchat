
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

// Authentication
if (
    empty($_SESSION["authenticated"]) ||
    $_SESSION["authenticated"] !== true ||
    !in_array($_SESSION["role"] ?? "", ["sender", "receiver"], true)
) {
    respond(401, ["success" => false, "error" => "Unauthorized"]);
}

// POST-only
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    respond(405, ["success" => false, "error" => "Method not allowed"]);
}

// CSRF validation
$token = $_SERVER["HTTP_X_CSRF_TOKEN"] ?? "";

if (
    !is_string($token) ||
    !is_string($_SESSION["csrf_token"] ?? null) ||
    !hash_equals($_SESSION["csrf_token"], $token)
) {
    respond(403, ["success" => false, "error" => "Invalid security token"]);
}

// Validate upload ID
$uploadId = $_POST["upload_id"] ?? "";

if (
    !is_string($uploadId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/',
        $uploadId
    )
) {
    respond(422, ["success" => false, "error" => "Invalid upload ID"]);
}

// Validate chunk index
$rawIndex = $_POST["chunk_index"] ?? null;

if (
    !is_string($rawIndex) ||
    !ctype_digit($rawIndex) ||
    !isset($_FILES["chunk"]) ||
    !is_array($_FILES["chunk"])
) {
    respond(422, ["success" => false, "error" => "Invalid chunk information"]);
}

$index = (int)$rawIndex;

// Get upload information
$stmt = $pdo->prepare(
    "SELECT upload_id, file_size, total_chunks, sender_role
     FROM media_files
     WHERE upload_id = ? AND upload_status = 'uploading'
     LIMIT 1"
);

$stmt->execute([$uploadId]);
$upload = $stmt->fetch();

if (!$upload || $upload["sender_role"] !== $_SESSION["role"]) {
    respond(404, ["success" => false, "error" => "Upload not found"]);
}

$totalSize = (int)$upload["file_size"];
$totalChunks = (int)$upload["total_chunks"];

if (
    $index >= $totalChunks ||
    $totalSize <= 0 ||
    $totalChunks <= 0
) {
    respond(422, ["success" => false, "error" => "Invalid chunk index"]);
}

// Validate uploaded chunk
$file = $_FILES["chunk"];

if (
    !isset($file["error"], $file["tmp_name"], $file["size"]) ||
    $file["error"] !== UPLOAD_ERR_OK ||
    !is_string($file["tmp_name"]) ||
    !is_uploaded_file($file["tmp_name"])
) {
    respond(400, ["success" => false, "error" => "Chunk upload failed"]);
}

// Expected chunk size
$chunkSize = 1048576;

$expectedSize = ($index === $totalChunks - 1)
    ? $totalSize - ($chunkSize * ($totalChunks - 1))
    : $chunkSize;

if (
    $expectedSize <= 0 ||
    (int)$file["size"] !== $expectedSize
) {
    respond(422, ["success" => false, "error" => "Incorrect chunk size"]);
}

// Prepare upload directory
$uploadDir = CHUNKS_DIR . DIRECTORY_SEPARATOR . $uploadId;

if (!is_dir($uploadDir) && !mkdir($uploadDir, 0700, true)) {
    respond(500, ["success" => false, "error" => "Could not create chunk folder"]);
}

$chunkPath = $uploadDir . DIRECTORY_SEPARATOR . $index . ".part";
$saved = false;

try {
    $pdo->beginTransaction();

    // Lock upload record to prevent simultaneous chunk operations
    $lock = $pdo->prepare(
        "SELECT id
         FROM media_files
         WHERE upload_id = ?
           AND upload_status = 'uploading'
           AND sender_role = ?
         FOR UPDATE"
    );

    $lock->execute([$uploadId, $_SESSION["role"]]);

    if (!$lock->fetch()) {
        $pdo->rollBack();
        respond(404, ["success" => false, "error" => "Upload not found"]);
    }

    // Check duplicate chunk
    $check = $pdo->prepare(
        "SELECT id FROM upload_chunks
         WHERE upload_id = ? AND chunk_index = ?
         LIMIT 1"
    );

    $check->execute([$uploadId, $index]);

    if ($check->fetch()) {
        $pdo->rollBack();
        respond(409, ["success" => false, "error" => "Chunk already uploaded"]);
    }

    // Save chunk
    if (!move_uploaded_file($file["tmp_name"], $chunkPath)) {
        $pdo->rollBack();
        respond(500, ["success" => false, "error" => "Could not save chunk"]);
    }

    $saved = true;

    // Store chunk metadata
    $insert = $pdo->prepare(
        "INSERT INTO upload_chunks
        (upload_id, chunk_index, chunk_size, storage_path)
        VALUES (?, ?, ?, ?)"
    );

    $insert->execute([
        $uploadId,
        $index,
        $expectedSize,
        $chunkPath
    ]);

    $pdo->commit();

    respond(200, [
        "success" => true,
        "chunk_index" => $index,
        "message" => "Chunk uploaded successfully"
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Remove orphan file if database operation failed
    if ($saved && is_file($chunkPath)) {
        unlink($chunkPath);
    }

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Could not save chunk"
    ]);
}
