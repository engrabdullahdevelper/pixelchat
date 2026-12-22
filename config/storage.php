
<?php

$storageRoot = dirname(__DIR__, 3)
    . DIRECTORY_SEPARATOR
    . "pixelchat_storage";

$chunksDir = $storageRoot . DIRECTORY_SEPARATOR . "chunks";
$filesDir = $storageRoot . DIRECTORY_SEPARATOR . "files";

$directories = [$storageRoot, $chunksDir, $filesDir];

foreach ($directories as $directory) {
    if (!is_dir($directory)) {
        if (!mkdir($directory, 0700, true)) {
            throw new RuntimeException("Storage directory could not be created.");
        }
    }

    if (!is_writable($directory)) {
        throw new RuntimeException("Storage directory is not writable.");
    }
}

define("STORAGE_ROOT", $storageRoot);
define("CHUNKS_DIR", $chunksDir);
define("FILES_DIR", $filesDir);
