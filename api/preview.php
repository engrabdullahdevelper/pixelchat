
<?php
session_start();

require_once "../config/database.php";
require_once "../config/storage.php";

function fail($status, $message) {
    http_response_code($status);
    exit($message);
}

if (
    empty($_SESSION["authenticated"]) ||
    $_SESSION["authenticated"] !== true ||
    !in_array($_SESSION["role"] ?? "", ["sender", "receiver"], true)
) {
    fail(401, "Unauthorized");
}

$fileId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$fileId || $fileId <= 0) {
    fail(400, "Invalid file ID");
}

$stmt = $pdo->prepare("
    SELECT stored_filename, file_size, mime_type, upload_status
    FROM media_files
    WHERE id = ? AND conversation_id = 1
    LIMIT 1
");

$stmt->execute([$fileId]);
$file = $stmt->fetch();

if (!$file || $file["upload_status"] !== "completed") {
    fail(404, "File not found");
}

$path = FILES_DIR . DIRECTORY_SEPARATOR . $file["stored_filename"];

$realPath = realpath($path);
$realDirectory = realpath(FILES_DIR);

if (
    !$realPath ||
    !$realDirectory ||
    dirname($realPath) !== $realDirectory ||
    !is_file($realPath)
) {
    fail(404, "File not found");
}

$size = filesize($realPath);

if ($size === false || $size != (int)$file["file_size"]) {
    fail(500, "File integrity check failed");
}

$mime = $file["mime_type"] ?: "application/octet-stream";

if (
    strpos($mime, "image/") !== 0 &&
    strpos($mime, "video/") !== 0
) {
    fail(403, "Preview not allowed");
}

$start = 0;
$end = $size - 1;
$status = 200;

if (isset($_SERVER["HTTP_RANGE"])) {
    if (!preg_match('/bytes=(\d*)-(\d*)/', $_SERVER["HTTP_RANGE"], $matches)) {
        header("Content-Range: bytes */" . $size);
        fail(416, "Invalid range");
    }

    if ($matches[1] === "" && $matches[2] !== "") {
        $suffix = (int)$matches[2];

        if ($suffix <= 0) {
            header("Content-Range: bytes */" . $size);
            fail(416, "Invalid range");
        }

        $start = max(0, $size - $suffix);
    } else {
        $start = (int)$matches[1];

        if ($matches[2] !== "") {
            $end = (int)$matches[2];
        }
    }

    if ($start >= $size || $end < $start) {
        header("Content-Range: bytes */" . $size);
        fail(416, "Range not satisfiable");
    }

    $end = min($end, $size - 1);
    $status = 206;
}

$length = $end - $start + 1;

http_response_code($status);

header("Content-Type: " . $mime);
header("Content-Length: " . $length);
header("Accept-Ranges: bytes");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: private, no-store");

if ($status === 206) {
    header("Content-Range: bytes $start-$end/$size");
}

while (ob_get_level()) {
    ob_end_clean();
}

$handle = fopen($realPath, "rb");

if (!$handle) {
    fail(500, "Could not open file");
}

fseek($handle, $start);

$remaining = $length;

while ($remaining > 0 && !feof($handle)) {
    $chunk = fread($handle, min(8192, $remaining));

    if ($chunk === false || $chunk === "") {
        break;
    }

    echo $chunk;
    $remaining -= strlen($chunk);

    flush();
}

fclose($handle);
exit;
