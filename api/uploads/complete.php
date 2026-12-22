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

// POST only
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

// Validate JSON
$data = json_decode(file_get_contents("php://input"), true);

if (!is_array($data)) {
    respond(400, ["success" => false, "error" => "Invalid request"]);
}

// Validate upload ID
$uploadId = $data["upload_id"] ?? "";

if (
    !is_string($uploadId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/',
        $uploadId
    )
) {
    respond(422, ["success" => false, "error" => "Invalid upload ID"]);
}

$chunkSize = 1048576;
$tempPath = null;
$finalPath = null;
$fileFinalized = false;
$databaseCommitted = false;

try {
    // Lock this upload so chunks cannot be added during finalization
    $pdo->beginTransaction();

    $stmt = $pdo->prepare(
        "SELECT id, file_size, total_chunks, stored_filename,
                original_filename, sender_role
         FROM media_files
         WHERE upload_id = ?
           AND upload_status = 'uploading'
           AND sender_role = ?
         LIMIT 1
         FOR UPDATE"
    );

    $stmt->execute([$uploadId, $_SESSION["role"]]);
    $upload = $stmt->fetch();

    if (!$upload) {
        $pdo->rollBack();
        respond(404, ["success" => false, "error" => "Upload not found"]);
    }

    $totalSize = (int)$upload["file_size"];
    $totalChunks = (int)$upload["total_chunks"];
    $storedFilename = $upload["stored_filename"];

    // Validate stored upload information
    if (
        $totalSize <= 0 ||
        $totalChunks <= 0 ||
        $totalChunks !== intdiv($totalSize - 1, $chunkSize) + 1 ||
        !is_string($storedFilename) ||
        !preg_match('/^[a-f0-9]{48}$/', $storedFilename)
    ) {
        throw new RuntimeException("Invalid upload metadata");
    }

    $chunkStmt = $pdo->prepare(
        "SELECT chunk_index, chunk_size
         FROM upload_chunks
         WHERE upload_id = ?
         ORDER BY chunk_index ASC"
    );

    $chunkStmt->execute([$uploadId]);
    $chunks = $chunkStmt->fetchAll();

    if (count($chunks) !== $totalChunks) {
        $pdo->rollBack();

        respond(409, [
            "success" => false,
            "error" => "Some chunks are still missing"
        ]);
    }

    $finalPath = FILES_DIR . DIRECTORY_SEPARATOR . $storedFilename;

    if (file_exists($finalPath)) {
        throw new RuntimeException("Final file already exists");
    }

    $tempPath = FILES_DIR . DIRECTORY_SEPARATOR
        . $storedFilename . "." . bin2hex(random_bytes(8)) . ".tmp";

    $output = fopen($tempPath, "xb");

    if (!$output) {
        throw new RuntimeException("Cannot create temporary file");
    }

    $written = 0;

    try {
        foreach ($chunks as $index => $chunk) {
            $expectedSize = ($index === $totalChunks - 1)
                ? $totalSize - ($chunkSize * ($totalChunks - 1))
                : $chunkSize;

            $chunkPath = CHUNKS_DIR . DIRECTORY_SEPARATOR
                . $uploadId . DIRECTORY_SEPARATOR
                . $index . ".part";

            if (
                (int)$chunk["chunk_index"] !== $index ||
                (int)$chunk["chunk_size"] !== $expectedSize ||
                !is_file($chunkPath) ||
                filesize($chunkPath) !== $expectedSize
            ) {
                throw new RuntimeException("Chunk verification failed");
            }

            $input = fopen($chunkPath, "rb");

            if (!$input) {
                throw new RuntimeException("Cannot read uploaded chunk");
            }

            try {
                while (!feof($input)) {
                    $buffer = fread($input, 1024 * 1024);

                    if ($buffer === false) {
                        throw new RuntimeException("Chunk read failed");
                    }

                    if ($buffer === "") {
                        continue;
                    }

                    $length = strlen($buffer);
                    $offset = 0;

                    while ($offset < $length) {
                        $result = fwrite(
                            $output,
                            substr($buffer, $offset)
                        );

                        if ($result === false || $result === 0) {
                            throw new RuntimeException("File write failed");
                        }

                        $offset += $result;
                        $written += $result;
                    }
                }
            } finally {
                fclose($input);
            }
        }
    } finally {
        fclose($output);
    }

    // Verify complete file size
    if (
        $written !== $totalSize ||
        !is_file($tempPath) ||
        filesize($tempPath) !== $totalSize
    ) {
        throw new RuntimeException("Final file size verification failed");
    }

    // Calculate SHA-256
    $sha256 = hash_file("sha256", $tempPath);

    if ($sha256 === false) {
        throw new RuntimeException("SHA-256 calculation failed");
    }

    // Detect MIME type
    $mime = "application/octet-stream";

    if (class_exists("finfo")) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo->file($tempPath);

        if ($detectedMime !== false) {
            $mime = $detectedMime;
        }
    }

    $extension = strtolower(
        pathinfo($upload["original_filename"], PATHINFO_EXTENSION)
    );

    // Move verified file to final storage location
    if (!rename($tempPath, $finalPath)) {
        throw new RuntimeException("Could not finalize file");
    }

    $fileFinalized = true;

    // Update database
    $update = $pdo->prepare(
        "UPDATE media_files
         SET sha256 = ?,
             mime_type = ?,
             extension = ?,
             upload_status = 'completed'
         WHERE id = ?
           AND upload_status = 'uploading'"
    );

    $update->execute([
        $sha256,
        $mime,
        $extension,
        $upload["id"]
    ]);

    if ($update->rowCount() !== 1) {
        throw new RuntimeException("Upload status update failed");
    }

    // Commit database changes
    $pdo->commit();
    $databaseCommitted = true;

    // Remove chunk metadata after successful completion
    $delete = $pdo->prepare(
        "DELETE FROM upload_chunks WHERE upload_id = ?"
    );

    $delete->execute([$uploadId]);

    // Remove physical chunk files
    $chunkDir = CHUNKS_DIR . DIRECTORY_SEPARATOR . $uploadId;

    if (is_dir($chunkDir)) {
        foreach (glob($chunkDir . DIRECTORY_SEPARATOR . "*.part") ?: [] as $path) {
            if (is_file($path)) {
                unlink($path);
            }
        }

        @rmdir($chunkDir);
    }

    respond(200, [
        "success" => true,
        "message" => "File uploaded and verified successfully",
        "size" => $written,
        "sha256" => $sha256
    ]);

} catch (Throwable $e) {

    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    // Remove incomplete temporary/final file after failure
    if (
    !$databaseCommitted &&
    $fileFinalized &&
    $finalPath &&
    is_file($finalPath)
) {
    unlink($finalPath);
}

    if ($fileFinalized && $finalPath && is_file($finalPath)) {
        unlink($finalPath);
    }

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Could not finalize uploaded file"
    ]);
}