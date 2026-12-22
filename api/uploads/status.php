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

// GET only
if ($_SERVER["REQUEST_METHOD"] !== "GET") {
    respond(405, ["success" => false, "error" => "Method not allowed"]);
}

// Validate upload ID
$uploadId = $_GET["upload_id"] ?? "";

if (
    !is_string($uploadId) ||
    !preg_match(
        '/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/',
        $uploadId
    )
) {
    respond(422, ["success" => false, "error" => "Invalid upload ID"]);
}

try {
    // Only allow the owner of this upload to view its status
    $stmt = $pdo->prepare(
        "SELECT id, file_size, total_chunks, upload_status
         FROM media_files
         WHERE upload_id = ?
           AND sender_role = ?
         LIMIT 1"
    );

    $stmt->execute([$uploadId, $_SESSION["role"]]);
    $upload = $stmt->fetch();

    if (!$upload) {
        respond(404, ["success" => false, "error" => "Upload not found"]);
    }

    $chunkStmt = $pdo->prepare(
        "SELECT chunk_index
         FROM upload_chunks
         WHERE upload_id = ?
         ORDER BY chunk_index ASC"
    );

    $chunkStmt->execute([$uploadId]);

    $uploadedChunks = array_map(
        "intval",
        $chunkStmt->fetchAll(PDO::FETCH_COLUMN)
    );

    respond(200, [
        "success" => true,
        "upload_status" => $upload["upload_status"],
        "file_size" => (int)$upload["file_size"],
        "total_chunks" => (int)$upload["total_chunks"],
        "uploaded_chunks" => $uploadedChunks
    ]);

} catch (Throwable $e) {

    error_log($e->getMessage());

    respond(500, [
        "success" => false,
        "error" => "Could not retrieve upload status"
    ]);
}