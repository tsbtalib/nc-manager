<?php
if (function_exists('opcache_invalidate')) {
    opcache_invalidate(__FILE__, true);
}
error_reporting(0);
ini_set('display_errors', '0');
set_time_limit(0);
ini_set('memory_limit', '512M');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST');

$logFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ncm_zip_debug.log';
function ziplog(string $msg): void {
    global $logFile;
    file_put_contents($logFile, date('Y-m-d H:i:s') . ' ' . $msg . PHP_EOL, FILE_APPEND);
}

// Catch fatal errors and always return valid JSON
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
        ziplog('FATAL: ' . $err['message'] . ' in ' . $err['file'] . ':' . $err['line']);
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'error' => 'Fatal PHP error: ' . $err['message']]);
    }
});

ziplog('=== Start zip-local.php ===');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!class_exists('ZipArchive')) {
    ziplog('ERROR: ZipArchive class not available');
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'PHP ZipArchive extension is not available.']);
    exit;
}

function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $entries = @scandir($dir);
    if ($entries === false) return;
    foreach (array_diff($entries, ['.', '..']) as $file) {
        $path = $dir . '/' . $file;
        is_dir($path) ? rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function addDirToZip(ZipArchive $zip, string $dir, string $zipPath): void {
    $entries = @scandir($dir);
    if ($entries === false) return;
    foreach (array_diff($entries, ['.', '..']) as $file) {
        $path = $dir . '/' . $file;
        $zpath = ($zipPath ? $zipPath . '/' : '') . $file;
        if (is_dir($path)) {
            $zip->addEmptyDir($zpath);
            addDirToZip($zip, $path, $zpath);
        } else {
            $zip->addFile($path, $zpath);
        }
    }
}

$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ncm_zip_' . uniqid();
if (!mkdir($tmpDir, 0777, true)) {
    ziplog('ERROR: Failed to create temp dir: ' . $tmpDir);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Failed to create temp directory.']);
    exit;
}

$zipFile = '';

ziplog('POST size: ' . $_SERVER['CONTENT_LENGTH'] . ' bytes');
ziplog('FILES keys: ' . (empty($_FILES) ? 'EMPTY' : implode(',', array_keys($_FILES))));
if (!empty($_FILES['files'])) {
    $f = $_FILES['files'];
    ziplog('files keys: ' . implode(',', array_keys($f)));
    ziplog('files count: ' . (isset($f['tmp_name']) ? (is_array($f['tmp_name']) ? count($f['tmp_name']) : 1) : 0));
} else if (!empty($_FILES)) {
    ziplog('FILES structure dump: ' . print_r($_FILES, true));
}

try {
    if (empty($_FILES['files']) || empty($_FILES['files']['tmp_name'])) {
        ziplog('No files in $_FILES — check post_max_size and upload_max_filesize');
        throw new Exception('No files received. Check that your PHP post_max_size and upload_max_filesize are large enough.');
    }

    $totalFiles = is_array($_FILES['files']['tmp_name']) ? count($_FILES['files']['tmp_name']) : 1;
    ziplog('Received ' . $totalFiles . ' files');

    $savedCount = 0;
    foreach ($_FILES['files']['tmp_name'] as $i => $tmpName) {
        if ($_FILES['files']['error'][$i] !== UPLOAD_ERR_OK) {
            ziplog('Upload error for file ' . $i . ': code ' . $_FILES['files']['error'][$i]);
            continue;
        }
        $relPath = $_POST['paths'][$i] ?? $_FILES['files']['name'][$i];
        $targetPath = $tmpDir . '/' . $relPath;
        $dir = dirname($targetPath);
        if (!is_dir($dir)) mkdir($dir, 0777, true);
        if (move_uploaded_file($tmpName, $targetPath)) {
            $savedCount++;
        } else {
            ziplog('Failed to move uploaded file: ' . $relPath);
        }
    }

    if ($savedCount === 0) {
        throw new Exception('No files were saved successfully.');
    }
    ziplog('Saved ' . $savedCount . ' files to temp dir');

    $zipFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ncm_archive_' . uniqid() . '.zip';
    $zip = new ZipArchive();

    // CREATE (1) | OVERWRITE (8) = 9 — create new, overwrite if exists
    $zipFlags = 9;
    if (defined('ZipArchive::CREATE') && defined('ZipArchive::OVERWRITE')) {
        $zipFlags = ZipArchive::CREATE | ZipArchive::OVERWRITE;
    }
    ziplog('Opening zip: ' . $zipFile . ' with flags: ' . $zipFlags);

    $openResult = $zip->open($zipFile, $zipFlags);
    if ($openResult !== true) {
        ziplog('ZipArchive::open returned: ' . var_export($openResult, true));
        throw new Exception('Failed to create zip archive at ' . $zipFile . ' (code: ' . $openResult . ')');
    }

    addDirToZip($zip, $tmpDir, '');

    if (!$zip->close()) {
        throw new Exception('Failed to finalize zip archive.');
    }
    ziplog('Zip created: ' . $zipFile . ' size=' . filesize($zipFile));

    // Cleanup temp files
    rrmdir($tmpDir);

    if (!file_exists($zipFile)) {
        throw new Exception('Zip file was not created.');
    }

    $zipSize = filesize($zipFile);
    ziplog('Returning zip file, size=' . $zipSize);

    // Return zip file
    header('Content-Type: application/zip');
    header('Content-Length: ' . $zipSize);
    readfile($zipFile);
    @unlink($zipFile);
    ziplog('Zip sent and cleaned up');
    exit;

} catch (Exception $e) {
    ziplog('ERROR: ' . $e->getMessage());
    if ($zipFile && file_exists($zipFile)) @unlink($zipFile);
    if (is_dir($tmpDir)) rrmdir($tmpDir);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
    exit;
}
