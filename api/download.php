
<?php
session_start();

require_once "../config/database.php";
require_once "../config/storage.php";

// =========================
// AUTHENTICATION
// =========================

if (
    empty($_SESSION["authenticated"]) ||
    $_SESSION["authenticated"] !== true ||
    !in_array($_SESSION["role"] ?? "", ["sender", "receiver"], true)
) {
    http_response_code(401);
    exit("Unauthorized");
}

// =========================
// REQUEST METHOD
// =========================

$method = $_SERVER["REQUEST_METHOD"] ?? "";

if (!in_array($method, ["GET", "HEAD"], true)) {
    http_response_code(405);
    header("Allow: GET, HEAD");
    exit("Method not allowed");
}

// =========================
// FILE ID
// =========================

$fileId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$fileId || $fileId < 1) {
    http_response_code(400);
    exit("Invalid file ID");
}

// =========================
// GET FILE INFORMATION
// =========================

$stmt = $pdo->prepare("
    SELECT original_filename, file_size, mime_type, storage_path
    FROM media_files
    WHERE id = ?
      AND upload_status = 'completed'
    LIMIT 1
");

$stmt->execute([$fileId]);
$file = $stmt->fetch();

if (!$file) {
    http_response_code(404);
    exit("File not found");
}

// =========================
// VERIFY STORAGE PATH
// =========================

$basePath = realpath(FILES_DIR);
$filePath = realpath($file["storage_path"]);

if (
    $basePath === false ||
    $filePath === false ||
    !is_file($filePath) ||
    dirname($filePath) !== $basePath
) {
    http_response_code(404);
    exit("File unavailable");
}

// =========================
// VERIFY FILE SIZE
// =========================

$fileSize = filesize($filePath);

if (
    $fileSize === false ||
    $fileSize !== (int)$file["file_size"] ||
    $fileSize <= 0
) {
    http_response_code(500);
    exit("File integrity check failed");
}

// =========================
// PREPARE RESPONSE
// =========================

$filename = basename($file["original_filename"]);

$asciiFilename = preg_replace(
    '/[^A-Za-z0-9._-]/',
    '_',
    $filename
);

$mime = $file["mime_type"] ?: "application/octet-stream";

$disposition = (
    str_starts_with($mime, "video/") ||
    str_starts_with($mime, "image/")
) ? "inline" : "attachment";

// =========================
// DISABLE OUTPUT BUFFERING
// =========================

@ini_set("zlib.output_compression", "0");
@ini_set("output_buffering", "0");

while (ob_get_level() > 0) {
    ob_end_clean();
}

set_time_limit(0);
ignore_user_abort(false);

// =========================
// RANGE INITIALIZATION
// =========================

$start = 0;
$end = $fileSize - 1;
$statusCode = 200;

$range = $_SERVER["HTTP_RANGE"] ?? "";

// =========================
// HANDLE HTTP RANGE
// =========================

if ($range !== "") {

    $range = trim($range);

    if (
        strpos($range, ",") !== false ||
        !preg_match('/^bytes=(\d*)-(\d*)$/', $range, $matches) ||
        ($matches[1] === "" && $matches[2] === "")
    ) {
        http_response_code(416);
        header("Content-Range: bytes */" . $fileSize);
        exit;
    }

    if ($matches[1] === "") {

        // Last N bytes
        $suffix = (int)$matches[2];

        if ($suffix <= 0) {
            http_response_code(416);
            header("Content-Range: bytes */" . $fileSize);
            exit;
        }

        $start = max(0, $fileSize - $suffix);

    } else {

        $start = (int)$matches[1];

        if ($matches[2] !== "") {
            $end = (int)$matches[2];
        }
    }

    if ($start >= $fileSize || $end < $start) {
        http_response_code(416);
        header("Content-Range: bytes */" . $fileSize);
        exit;
    }

    $end = min($end, $fileSize - 1);

    $statusCode = 206;
}

// =========================
// OPEN FILE
// =========================

$handle = fopen($filePath, "rb");

if (!$handle) {
    http_response_code(500);
    exit("Could not open file");
}

if (fseek($handle, $start) !== 0) {
    fclose($handle);
    http_response_code(500);
    exit("Could not seek file");
}

// =========================
// RESPONSE HEADERS
// =========================

$length = $end - $start + 1;

http_response_code($statusCode);

header("Content-Type: " . $mime);

header(
    "Content-Disposition: " . $disposition .
    '; filename="' . $asciiFilename .
    '"; filename*=UTF-8\'\'' . rawurlencode($filename)
);

header("Content-Length: " . $length);
header("Accept-Ranges: bytes");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: private, no-store");
header("Content-Encoding: identity");

if ($statusCode === 206) {
    header(
        "Content-Range: bytes " .
        $start . "-" . $end . "/" . $fileSize
    );
}

// HEAD: Headers only
if ($method === "HEAD") {
    fclose($handle);
    exit;
}

// =========================
// STREAM ORIGINAL FILE
// =========================

$bufferSize = 1024 * 1024;
$remaining = $length;

while ($remaining > 0) {

    if (connection_aborted()) {
        break;
    }

    $readSize = min($bufferSize, $remaining);

    $buffer = fread($handle, $readSize);

    if ($buffer === false || $buffer === "") {
        break;
    }

    echo $buffer;

    $remaining -= strlen($buffer);

    flush();
}

fclose($handle);
exit;
