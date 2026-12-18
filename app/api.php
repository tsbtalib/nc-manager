<?php
session_start();
header('Content-Type: application/json');

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Configuration file not found.']);
    exit;
}

$config = require $configFile;

/* ===================== FTP Helpers ===================== */

function ftpConnect(array $cfg)
{
    $conn = @ftp_connect($cfg['host'], $cfg['port'], $cfg['timeout']);
    if (!$conn) {
        throw new Exception('Unable to connect to FTP server: ' . $cfg['host'] . ':' . $cfg['port']);
    }
    if (!@ftp_login($conn, $cfg['user'], $cfg['pass'])) {
        ftp_close($conn);
        throw new Exception('FTP login failed. Check your username and password.');
    }
    if (!empty($cfg['passive'])) {
        ftp_pasv($conn, true);
    }
    return $conn;
}

function parseRawList(array $lines): array
{
    $items = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '' || preg_match('/^total\s+\d+$/i', $line)) {
            continue;
        }
        $parts = preg_split('/\s+/', $line, 9);
        if (count($parts) < 9) {
            continue;
        }
        $items[] = [
            'name'   => $parts[8],
            'is_dir' => $parts[0][0] === 'd',
            'size'   => (int) $parts[4],
            'date'   => $parts[5] . ' ' . $parts[6] . ' ' . $parts[7],
            'perms'  => $parts[0],
        ];
    }
    return $items;
}

function ftpDeleteRecursive($conn, string $dir): bool
{
    $original = ftp_pwd($conn);
    if (!@ftp_chdir($conn, $dir)) {
        return false;
    }
    $list = ftp_rawlist($conn, '.');
    if ($list) {
        $items = parseRawList($list);
        foreach ($items as $item) {
            if ($item['name'] === '.' || $item['name'] === '..') {
                continue;
            }
            $child = $dir . '/' . $item['name'];
            if ($item['is_dir']) {
                ftpDeleteRecursive($conn, $child);
            } else {
                @ftp_delete($conn, $child);
            }
        }
    }
    ftp_chdir($conn, $original);
    return @ftp_rmdir($conn, $dir);
}

/* ===================== phpseclib SFTP Helpers ===================== */

require_once __DIR__ . '/phpseclib/autoload.php';

use phpseclib3\Net\SFTP;
use phpseclib3\Net\SSH2;
use phpseclib3\Exception\NoSupportedAlgorithmsException;

function sftpConnect(array $cfg): SFTP
{
    $sftp = new SFTP($cfg['host'], $cfg['port']);
    if (!$sftp->login($cfg['user'], $cfg['pass'])) {
        throw new Exception('SSH/SFTP authentication failed. Check your username and password.');
    }
    return $sftp;
}

function modeToPerms(int $mode): string
{
    $perms = '';
    $perms .= ($mode & 0x4000) === 0x4000 ? 'd' : '-';
    $perms .= ($mode & 0x0100) ? 'r' : '-';
    $perms .= ($mode & 0x0080) ? 'w' : '-';
    $perms .= ($mode & 0x0040) ? (($mode & 0x0800) ? 's' : 'x') : (($mode & 0x0800) ? 'S' : '-');
    $perms .= ($mode & 0x0020) ? 'r' : '-';
    $perms .= ($mode & 0x0010) ? 'w' : '-';
    $perms .= ($mode & 0x0008) ? (($mode & 0x0400) ? 's' : 'x') : (($mode & 0x0400) ? 'S' : '-');
    $perms .= ($mode & 0x0004) ? 'r' : '-';
    $perms .= ($mode & 0x0002) ? 'w' : '-';
    $perms .= ($mode & 0x0001) ? (($mode & 0x0200) ? 't' : 'x') : (($mode & 0x0200) ? 'T' : '-');
    return $perms;
}

function formatSftpDate(int $mtime): string
{
    $diff = time() - $mtime;
    if ($diff > 15552000) {
        return date('M d  Y', $mtime);
    }
    return date('M d H:i', $mtime);
}

function sftpList(SFTP $sftp, string $path): array
{
    $raw = $sftp->rawlist($path);
    if ($raw === false) {
        throw new Exception('Cannot open directory: ' . $path);
    }
    $items = [];
    foreach ($raw as $name => $stat) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $items[] = [
            'name'   => $name,
            'is_dir' => ($stat['mode'] & 0x4000) === 0x4000,
            'size'   => (int) $stat['size'],
            'date'   => formatSftpDate($stat['mtime']),
            'perms'  => modeToPerms($stat['mode']),
        ];
    }
    return $items;
}

function sftpDeleteRecursive(SFTP $sftp, string $path): bool
{
    return $sftp->delete($path, true);
}

/* ===================== Path Helpers ===================== */

function resolvePath(string $path, array $cfg, string $connType = ''): string
{
    if ($connType === 'ftp') {
        return $path;
    }
    $base = rtrim($cfg['base_dir'] ?? '/', '/');
    if ($base === '' || $base === '/') {
        return $path;
    }
    return $base . '/' . ltrim($path, '/');
}

function makeRelative(string $path, array $cfg): string
{
    $base = rtrim($cfg['base_dir'] ?? '/', '/');
    if ($base === '' || $base === '/') {
        return $path;
    }
    $prefix = $base . '/';
    if (strpos($path, $prefix) === 0) {
        return '/' . substr($path, strlen($prefix));
    }
    return $path;
}

function ftpMkdirRecursive($conn, string $path) {
    $parts = array_filter(explode('/', $path));
    $current = '';
    foreach ($parts as $part) {
        $current .= '/' . $part;
        @ftp_mkdir($conn, $current);
    }
}

/* ===================== Local ZipArchive Helpers ===================== */

function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
        $path = $dir . '/' . $file;
        is_dir($path) ? rrmdir($path) : unlink($path);
    }
    rmdir($dir);
}

function sftpDownloadRecursive(SFTP $sftp, string $remote, string $local): void {
    $stat = $sftp->stat($remote);
    if ($stat === false) return;
    if ($stat['mode'] & 040000) {
        if (!is_dir($local)) mkdir($local, 0777, true);
        foreach ($sftp->nlist($remote) as $file) {
            if ($file === '.' || $file === '..') continue;
            sftpDownloadRecursive($sftp, $remote . '/' . $file, $local . '/' . $file);
        }
    } else {
        file_put_contents($local, $sftp->get($remote));
    }
}

function sftpUploadRecursive(SFTP $sftp, string $local, string $remote): void {
    if (is_dir($local)) {
        $sftp->mkdir($remote, -1, true);
        foreach (array_diff(scandir($local), ['.', '..']) as $file) {
            sftpUploadRecursive($sftp, $local . '/' . $file, $remote . '/' . $file);
        }
    } else {
        $sftp->put($remote, file_get_contents($local));
    }
}

function addDirectoryToZip(ZipArchive $zip, string $dir, string $zipPath): void {
    foreach (array_diff(scandir($dir), ['.', '..']) as $file) {
        $path = $dir . '/' . $file;
        $zpath = ($zipPath ? $zipPath . '/' : '') . $file;
        if (is_dir($path)) {
            $zip->addEmptyDir($zpath);
            addDirectoryToZip($zip, $path, $zpath);
        } else {
            $zip->addFile($path, $zpath);
        }
    }
}

/* ===================== Remote PHP Helper Runner ===================== */

/**
 * Probe whether the SSH server allows non-interactive shell command execution.
 * Returns true if a trivial `echo` command echoes the expected marker back.
 * Some hosts (SFTP-only, jailshell with ForceCommand, /bin/false shell) accept
 * the SSH login but silently drop exec requests; this lets us skip the remote
 * PHP path on such hosts.
 */
function sftpShellAvailable(SFTP $sftp): bool
{
    try {
        $marker = 'NCM_PROBE_' . bin2hex(random_bytes(4));
        $out = (string) $sftp->exec('echo ' . escapeshellarg($marker) . ' 2>&1');
        return strpos($out, $marker) !== false;
    } catch (\Throwable $e) {
        return false;
    }
}

/**
 * Upload a PHP helper script via SFTP and run it with the remote PHP CLI.
 * Tries several common PHP binary paths so it works on hosts where the
 * non-interactive SSH PATH does not include `php` (e.g. cPanel jailshell).
 * Throws Exception with the best diagnostic we can produce when the script
 * fails or produces no output.
 */
function sshExecPhpHelper(SFTP $sftp, array $cfg, string $scriptRemote, string $scriptBody, string $errorPrefix): void
{
    if (!@$sftp->put($scriptRemote, $scriptBody)) {
        throw new Exception($errorPrefix . ': could not upload helper script to "' . $scriptRemote . '". The target directory may be read-only.');
    }
    $ssh = new SSH2($cfg['host'], $cfg['port']);
    if (!$ssh->login($cfg['user'], $cfg['pass'])) {
        @$sftp->delete($scriptRemote);
        throw new Exception($errorPrefix . ': SSH login failed for command execution.');
    }
    $phpCandidates = ['php', '/usr/local/bin/php', '/usr/bin/php'];
    $output = '';
    $exitStatus = false;
    $usedPhp = '';
    foreach ($phpCandidates as $php) {
        $cmd = $php . ' -d display_errors=stderr -d error_reporting=E_ALL ' . escapeshellarg($scriptRemote) . ' 2>&1';
        $output = (string) $ssh->exec($cmd);
        $exitStatus = $ssh->getExitStatus();
        $usedPhp = $php;
        // 126/127 = command not found / not executable -> try next candidate
        if ($exitStatus === 127 || $exitStatus === 126) {
            continue;
        }
        break;
    }
    // Treat "OK" tail as success even when the server didn't relay an exit status.
    $outTrim = trim($output);
    $looksOK = ($outTrim === 'OK' || substr($outTrim, -3) === "\nOK" || substr($outTrim, -2) === 'OK');
    $isSuccess = ($exitStatus === 0) || ($exitStatus === false && $looksOK);
    if (!$isSuccess) {
        @$sftp->delete($scriptRemote);
        $msg = $outTrim;
        if ($msg === '') {
            $exitStr = ($exitStatus === false) ? 'no exit status returned by SSH server' : ('exit ' . $exitStatus);
            $msg = 'No output from remote PHP "' . $usedPhp . '" (' . $exitStr . '). The remote host may have shell exec disabled, the PHP Zip extension may be missing, or the target directory may be read-only.';
        }
        throw new Exception($errorPrefix . ': ' . $msg);
    }
    // Best-effort cleanup (script self-deletes on success, but make sure).
    @$sftp->delete($scriptRemote);
}

/* ===================== Local Fallback (download/extract/upload via SFTP) ===================== */

/**
 * Recursively download a remote file or directory to a local path, streaming
 * file content directly to disk to avoid loading whole files into memory.
 */
function sftpDownloadStreaming(SFTP $sftp, string $remote, string $local): void
{
    $stat = $sftp->stat($remote);
    if ($stat === false) {
        throw new Exception('Remote path not found: ' . $remote);
    }
    if (isset($stat['mode']) && ($stat['mode'] & 040000)) {
        if (!is_dir($local) && !@mkdir($local, 0777, true) && !is_dir($local)) {
            throw new Exception('Could not create local directory: ' . $local);
        }
        $entries = $sftp->nlist($remote);
        if ($entries === false) {
            throw new Exception('Could not list remote directory: ' . $remote);
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            sftpDownloadStreaming($sftp, $remote . '/' . $entry, $local . '/' . $entry);
        }
    } else {
        $parent = dirname($local);
        if (!is_dir($parent) && !@mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new Exception('Could not create local directory: ' . $parent);
        }
        if (!$sftp->get($remote, $local)) {
            throw new Exception('Failed to download: ' . $remote);
        }
    }
}

/**
 * Recursively upload a local file or directory to a remote path, streaming
 * file content from disk via SFTP::SOURCE_LOCAL_FILE.
 */
function sftpUploadStreaming(SFTP $sftp, string $local, string $remote): void
{
    if (is_dir($local)) {
        if (!$sftp->is_dir($remote)) {
            $sftp->mkdir($remote, -1, true);
        }
        foreach (array_diff(scandir($local), ['.', '..']) as $entry) {
            sftpUploadStreaming($sftp, $local . '/' . $entry, $remote . '/' . $entry);
        }
    } else {
        $parent = dirname($remote);
        if ($parent !== '' && $parent !== '.' && !$sftp->is_dir($parent)) {
            $sftp->mkdir($parent, -1, true);
        }
        if (!$sftp->put($remote, $local, SFTP::SOURCE_LOCAL_FILE)) {
            throw new Exception('Failed to upload: ' . $remote);
        }
    }
}

/**
 * Extract a remote zip locally on this server, then upload the extracted
 * tree back via SFTP. Works on any SSH/SFTP host even when shell exec is
 * disabled or the remote PHP lacks the Zip extension.
 */
function extractZipLocally(SFTP $sftp, string $remoteZipPath, string $remoteDestDir): void
{
    if (!class_exists('ZipArchive')) {
        throw new Exception('Local ZipArchive extension is not available on this PHP server; cannot fall back to local extraction.');
    }
    $localZip = tempnam(sys_get_temp_dir(), 'ncm_zip_');
    if ($localZip === false) {
        throw new Exception('Could not create local temp file for zip download.');
    }
    if (!$sftp->get($remoteZipPath, $localZip)) {
        @unlink($localZip);
        throw new Exception('Failed to download remote zip "' . $remoteZipPath . '" for local extraction.');
    }
    $zip = new ZipArchive();
    $openRes = $zip->open($localZip);
    if ($openRes !== true) {
        @unlink($localZip);
        throw new Exception('Could not open downloaded zip locally (ZipArchive code ' . $openRes . ').');
    }
    $localExtractDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ncm_unzip_' . uniqid();
    if (!@mkdir($localExtractDir, 0777, true) && !is_dir($localExtractDir)) {
        $zip->close();
        @unlink($localZip);
        throw new Exception('Could not create local extraction directory.');
    }
    if (!$zip->extractTo($localExtractDir)) {
        $statusMsg = method_exists($zip, 'getStatusString') ? $zip->getStatusString() : '';
        $zip->close();
        @unlink($localZip);
        rrmdir($localExtractDir);
        throw new Exception('Local ZipArchive::extractTo() failed' . ($statusMsg !== '' ? ' (' . $statusMsg . ')' : '') . '.');
    }
    $zip->close();
    @unlink($localZip);
    if (!$sftp->is_dir($remoteDestDir)) {
        $sftp->mkdir($remoteDestDir, -1, true);
    }
    try {
        foreach (array_diff(scandir($localExtractDir), ['.', '..']) as $entry) {
            sftpUploadStreaming($sftp, $localExtractDir . '/' . $entry, rtrim($remoteDestDir, '/') . '/' . $entry);
        }
    } finally {
        rrmdir($localExtractDir);
    }
}

/**
 * Compress selected remote items locally on this server, then upload the
 * resulting zip back via SFTP. Same rationale as extractZipLocally.
 */
function compressLocally(SFTP $sftp, string $remoteSourceDir, array $items, string $remoteArchivePath): void
{
    if (!class_exists('ZipArchive')) {
        throw new Exception('Local ZipArchive extension is not available on this PHP server; cannot fall back to local compression.');
    }
    $localStaging = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ncm_zip_src_' . uniqid();
    if (!@mkdir($localStaging, 0777, true) && !is_dir($localStaging)) {
        throw new Exception('Could not create local staging directory.');
    }
    $localZip = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ncm_zip_out_' . uniqid() . '.zip';
    try {
        foreach ($items as $item) {
            $remoteItem = rtrim($remoteSourceDir, '/') . '/' . $item;
            $localItem  = $localStaging . '/' . $item;
            sftpDownloadStreaming($sftp, $remoteItem, $localItem);
        }
        $zip = new ZipArchive();
        $flags = ZipArchive::CREATE;
        if (defined('ZipArchive::OVERWRITE')) {
            $flags = ZipArchive::CREATE | ZipArchive::OVERWRITE;
        }
        if ($zip->open($localZip, $flags) !== true) {
            throw new Exception('Could not create local zip file.');
        }
        foreach ($items as $item) {
            $fp = $localStaging . '/' . $item;
            if (!file_exists($fp)) continue;
            if (is_dir($fp)) {
                $zip->addEmptyDir($item);
                addDirectoryToZip($zip, $fp, $item);
            } else {
                $zip->addFile($fp, $item);
            }
        }
        if (!$zip->close()) {
            throw new Exception('Failed to finalize local zip file.');
        }
        if (!$sftp->put($remoteArchivePath, $localZip, SFTP::SOURCE_LOCAL_FILE)) {
            throw new Exception('Failed to upload local zip to remote: ' . $remoteArchivePath);
        }
    } finally {
        if (file_exists($localZip)) @unlink($localZip);
        if (is_dir($localStaging)) rrmdir($localStaging);
    }
}

/* ===================== Action Router ===================== */

$action = $_REQUEST['action'] ?? '';

try {
    $connType = $config['type'] ?? 'ftp';

    switch ($action) {
        case 'test':
            $testConfig = $config;
            if (!empty($_POST['host'])) {
                $testConfig = [
                    'type'     => $_POST['type'] ?? 'ftp',
                    'host'     => $_POST['host'],
                    'port'     => (int) ($_POST['port'] ?? 21),
                    'user'     => $_POST['user'] ?? '',
                    'pass'     => $_POST['pass'] ?? '',
                    'passive'  => !empty($_POST['passive']),
                    'timeout'  => 30,
                    'base_dir' => '/',
                ];
            }
            if (($testConfig['type'] ?? 'ftp') === 'ssh') {
                $sftp = sftpConnect($testConfig);
                echo json_encode(['success' => true, 'message' => 'SSH/SFTP connection successful.']);
            } else {
                $conn = ftpConnect($testConfig);
                ftp_close($conn);
                echo json_encode(['success' => true, 'message' => 'FTP connection successful.']);
            }
            break;

        case 'list':
            $path = $_REQUEST['path'] ?? '/';
            $serverPath = resolvePath($path, $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $items = sftpList($sftp, $serverPath);
                echo json_encode(['success' => true, 'items' => $items, 'path' => $path, 'base_dir' => $config['base_dir'] ?? '/']);
            } else {
                $conn = ftpConnect($config);
                if (!@ftp_chdir($conn, $serverPath)) {
                    ftp_close($conn);
                    throw new Exception('Cannot change to directory: ' . $serverPath);
                }
                $raw = ftp_rawlist($conn, '.');
                if ($raw === false) {
                    $raw = [];
                }
                ftp_close($conn);
                $items = parseRawList($raw);
                echo json_encode(['success' => true, 'items' => $items, 'path' => $path, 'base_dir' => $config['base_dir'] ?? '/']);
            }
            break;

        case 'mkdir':
            $path = $_REQUEST['path'] ?? '';
            $name = $_REQUEST['name'] ?? '';
            if ($path === '' || $name === '') {
                throw new Exception('Directory path and name are required.');
            }
            $full = resolvePath(rtrim($path, '/') . '/' . $name, $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $res = $sftp->mkdir($full);
            } else {
                $conn = ftpConnect($config);
                $res = ftp_mkdir($conn, $full);
                ftp_close($conn);
            }
            if (!$res) {
                throw new Exception('Failed to create directory.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'delete':
            $path = $_REQUEST['path'] ?? '';
            $isDir = ($_REQUEST['is_dir'] ?? '0') === '1';
            if ($path === '') {
                throw new Exception('Path is required.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                if ($isDir) {
                    $res = sftpDeleteRecursive($sftp, $serverPath);
                } else {
                    $res = $sftp->delete($serverPath);
                }
            } else {
                $conn = ftpConnect($config);
                if ($isDir) {
                    $res = ftpDeleteRecursive($conn, $serverPath);
                } else {
                    $res = ftp_delete($conn, $serverPath);
                }
                ftp_close($conn);
            }
            if (!$res) {
                throw new Exception('Failed to delete.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'rename':
            $old = $_REQUEST['old'] ?? '';
            $new = $_REQUEST['new'] ?? '';
            if ($old === '' || $new === '') {
                throw new Exception('Old and new names are required.');
            }
            $oldServer = resolvePath($old, $config, $connType);
            $newServer = resolvePath($new, $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $res = $sftp->rename($oldServer, $newServer);
            } else {
                $conn = ftpConnect($config);
                $res = ftp_rename($conn, $oldServer, $newServer);
                ftp_close($conn);
            }
            if (!$res) {
                throw new Exception('Failed to rename.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'upload':
            $path = $_REQUEST['path'] ?? '/';
            $relativePath = $_REQUEST['relative_path'] ?? '';
            if (!isset($_FILES['file'])) {
                throw new Exception('No file received.');
            }
            $tmp  = $_FILES['file']['tmp_name'];
            $name = basename($_FILES['file']['name']);
            $relFile = $relativePath !== '' ? $relativePath : $name;
            $dest = resolvePath(rtrim($path, '/') . '/' . $relFile, $config, $connType);
            if (!is_uploaded_file($tmp)) {
                throw new Exception('Invalid upload.');
            }
            // Ensure parent directories exist
            $parentDir = dirname($dest);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $sftp->mkdir($parentDir, -1, true);
                $res = $sftp->put($dest, file_get_contents($tmp));
            } else {
                $conn = ftpConnect($config);
                ftpMkdirRecursive($conn, $parentDir);
                $res = ftp_put($conn, $dest, $tmp, FTP_BINARY);
                ftp_close($conn);
            }
            if (!$res) {
                throw new Exception('Upload failed.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'read':
            $path = $_REQUEST['path'] ?? '';
            if ($path === '') {
                throw new Exception('Path is required.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $content = $sftp->get($serverPath);
                if ($content === false) {
                    throw new Exception('Failed to read file.');
                }
            } else {
                $tmp = tempnam(sys_get_temp_dir(), 'ncm');
                $conn = ftpConnect($config);
                $res = ftp_get($conn, $tmp, $serverPath, FTP_BINARY);
                ftp_close($conn);
                if (!$res) {
                    unlink($tmp);
                    throw new Exception('Failed to read file.');
                }
                $content = file_get_contents($tmp);
                unlink($tmp);
            }
            if (strpos($content, "\0") !== false) {
                throw new Exception('Binary files cannot be edited in the text editor.');
            }
            echo json_encode(['success' => true, 'content' => $content]);
            break;

        case 'write':
            $path = $_POST['path'] ?? '';
            $content = $_POST['content'] ?? '';
            if ($path === '') {
                throw new Exception('Path is required.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $res = $sftp->put($serverPath, $content);
            } else {
                $tmp = tempnam(sys_get_temp_dir(), 'ncm');
                file_put_contents($tmp, $content);
                $conn = ftpConnect($config);
                $res = ftp_put($conn, $serverPath, $tmp, FTP_BINARY);
                ftp_close($conn);
                unlink($tmp);
            }
            if (!$res) {
                throw new Exception('Failed to save file.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'download':
            $path = $_REQUEST['path'] ?? '';
            if ($path === '') {
                throw new Exception('Path is required.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            $filename = basename($path);
            $tmp = tempnam(sys_get_temp_dir(), 'ncm');
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $data = $sftp->get($serverPath);
                if ($data === false) {
                    unlink($tmp);
                    throw new Exception('Download failed.');
                }
                file_put_contents($tmp, $data);
            } else {
                $conn = ftpConnect($config);
                $res = ftp_get($conn, $tmp, $serverPath, FTP_BINARY);
                ftp_close($conn);
                if (!$res) {
                    unlink($tmp);
                    throw new Exception('Download failed.');
                }
            }
            header('Content-Type: application/octet-stream');
            header('Content-Disposition: attachment; filename="' . $filename . '"');
            header('Content-Length: ' . filesize($tmp));
            readfile($tmp);
            unlink($tmp);
            exit;

        case 'copy':
            $src  = $_REQUEST['src'] ?? '';
            $dest = $_REQUEST['dest'] ?? '';
            if ($src === '' || $dest === '') {
                throw new Exception('Source and destination are required.');
            }
            $srcServer  = resolvePath($src, $config, $connType);
            $destServer = resolvePath(rtrim($dest, '/') . '/' . basename($src), $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $data = $sftp->get($srcServer);
                if ($data === false) {
                    throw new Exception('Failed to read source file.');
                }
                $res = $sftp->put($destServer, $data);
            } else {
                $tmp = tempnam(sys_get_temp_dir(), 'ncm');
                $conn = ftpConnect($config);
                $res = ftp_get($conn, $tmp, $srcServer, FTP_BINARY);
                if ($res) {
                    $res = ftp_put($conn, $destServer, $tmp, FTP_BINARY);
                }
                ftp_close($conn);
                unlink($tmp);
            }
            if (!$res) {
                throw new Exception('Copy failed.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'move':
            $src  = $_REQUEST['src'] ?? '';
            $dest = $_REQUEST['dest'] ?? '';
            if ($src === '' || $dest === '') {
                throw new Exception('Source and destination are required.');
            }
            $srcServer  = resolvePath($src, $config, $connType);
            $destServer = resolvePath(rtrim($dest, '/') . '/' . basename($src), $config, $connType);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $res = $sftp->rename($srcServer, $destServer);
            } else {
                $conn = ftpConnect($config);
                $res = ftp_rename($conn, $srcServer, $destServer);
                ftp_close($conn);
            }
            if (!$res) {
                throw new Exception('Move failed.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'chmod':
            $path = $_REQUEST['path'] ?? '';
            $value = $_REQUEST['value'] ?? '';
            $recursive = ($_REQUEST['recursive'] ?? '0') === '1';
            if ($path === '' || !preg_match('/^[0-7]{3}$/', $value)) {
                throw new Exception('Valid path and octal permission value are required.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            $mode = octdec($value);
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $res = $sftp->chmod($mode, $serverPath, $recursive);
            } else {
                $conn = ftpConnect($config);
                $res = ftp_chmod($conn, $mode, $serverPath);
                ftp_close($conn);
            }
            if (!$res) {
                throw new Exception('Failed to change permissions.');
            }
            echo json_encode(['success' => true]);
            break;

        case 'check_exists':
            $path = $_REQUEST['path'] ?? '';
            if ($path === '') {
                throw new Exception('Path is required.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            $exists = false;
            if ($connType === 'ssh') {
                $sftp = sftpConnect($config);
                $exists = $sftp->stat($serverPath) !== false;
            } else {
                $conn = ftpConnect($config);
                $list = ftp_nlist($conn, dirname($serverPath));
                ftp_close($conn);
                if ($list) {
                    $exists = in_array(basename($serverPath), array_map('basename', $list));
                }
            }
            echo json_encode(['success' => true, 'exists' => $exists]);
            break;

        case 'compress':
            $path = $_REQUEST['path'] ?? '';
            $items = json_decode($_REQUEST['items'] ?? '[]', true);
            $name = $_REQUEST['name'] ?? 'archive.zip';
            if (empty($items)) {
                throw new Exception('No items selected.');
            }
            if ($connType !== 'ssh') {
                throw new Exception('Compression is only supported via SSH/SFTP connections.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            $sftp = sftpConnect($config);
            $archiveName = rtrim($serverPath, '/') . '/' . $name;

            $remoteErr = null;
            $done = false;
            // Fast path: run a PHP script on the remote (only if shell exec works).
            if (sftpShellAvailable($sftp)) {
                $scriptName = 'ncm_compress_' . uniqid() . '.php';
                $scriptRemote = rtrim($serverPath, '/') . '/' . $scriptName;
                $script = '<?php
error_reporting(E_ALL);
ini_set("display_errors", "stderr");
ini_set("log_errors", "0");
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e["type"], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
        fwrite(STDERR, "FATAL: " . $e["message"] . " in " . $e["file"] . ":" . $e["line"] . "\n");
    }
});
$dir = dirname(__FILE__);
$items = ' . var_export($items, true) . ';
$zipFile = ' . var_export($archiveName, true) . ';
if (!class_exists("ZipArchive")) { fwrite(STDERR, "PHP Zip extension (ZipArchive) is not installed on the remote server.\n"); exit(2); }
if (!is_writable($dir)) { fwrite(STDERR, "Source directory is not writable (cannot create archive there): " . $dir . "\n"); exit(3); }
$zip = new ZipArchive();
$openRes = $zip->open($zipFile, ZipArchive::CREATE);
if ($openRes !== true) { fwrite(STDERR, "Cannot create zip (ZipArchive error code " . $openRes . "): " . $zipFile . "\n"); exit(4); }
function addDir($zip, $path, $zipPath) {
    foreach (array_diff(scandir($path), [".",".."]) as $file) {
        $fp = $path . "/" . $file;
        $zp = ($zipPath ? $zipPath . "/" : "") . $file;
        if (is_dir($fp)) { $zip->addEmptyDir($zp); addDir($zip, $fp, $zp); }
        else { $zip->addFile($fp, $zp); }
    }
}
foreach ($items as $item) {
    $fp = $dir . "/" . $item;
    if (!file_exists($fp)) { fwrite(STDERR, "Item not found: " . $fp . "\n"); $zip->close(); exit(5); }
    if (is_dir($fp)) { $zip->addEmptyDir($item); addDir($zip, $fp, $item); }
    else { $zip->addFile($fp, $item); }
}
if (!$zip->close()) { fwrite(STDERR, "Failed to finalize zip: " . $zipFile . "\n"); exit(6); }
@unlink(__FILE__);
echo "OK\n";
';
                try {
                    sshExecPhpHelper($sftp, $config, $scriptRemote, $script, 'Server-side compression failed');
                    $done = true;
                } catch (Exception $e) {
                    $remoteErr = $e->getMessage();
                }
            }
            // Fallback: download items, zip locally, upload archive.
            if (!$done) {
                try {
                    compressLocally($sftp, $serverPath, $items, $archiveName);
                } catch (Exception $e) {
                    $msg = 'Compression failed: ' . $e->getMessage();
                    if ($remoteErr !== null) {
                        $msg .= ' | Remote attempt also failed: ' . $remoteErr;
                    }
                    throw new Exception($msg);
                }
            }
            echo json_encode(['success' => true]);
            break;

        case 'extract':
            $path = $_REQUEST['path'] ?? '';
            $dest = $_REQUEST['dest'] ?? dirname($path);
            if ($path === '') {
                throw new Exception('Path is required.');
            }
            if ($connType !== 'ssh') {
                throw new Exception('Extraction is only supported via SSH/SFTP connections.');
            }
            $serverPath = resolvePath($path, $config, $connType);
            $destPath = resolvePath($dest, $config, $connType);
            $sftp = sftpConnect($config);

            $remoteErr = null;
            $done = false;
            // Fast path: run a PHP script on the remote (only if shell exec works).
            if (sftpShellAvailable($sftp)) {
                $scriptName = 'ncm_extract_' . uniqid() . '.php';
                $scriptRemote = rtrim($destPath, '/') . '/' . $scriptName;
                $script = '<?php
error_reporting(E_ALL);
ini_set("display_errors", "stderr");
ini_set("log_errors", "0");
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e && in_array($e["type"], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE], true)) {
        fwrite(STDERR, "FATAL: " . $e["message"] . " in " . $e["file"] . ":" . $e["line"] . "\n");
    }
});
$zipFile = ' . var_export($serverPath, true) . ';
$dest = ' . var_export($destPath, true) . ';
if (!class_exists("ZipArchive")) { fwrite(STDERR, "PHP Zip extension (ZipArchive) is not installed on the remote server.\n"); exit(2); }
if (!is_file($zipFile)) { fwrite(STDERR, "Zip file not found on server: " . $zipFile . "\n"); exit(3); }
if (!is_dir($dest)) {
    if (!@mkdir($dest, 0755, true) && !is_dir($dest)) { fwrite(STDERR, "Destination directory does not exist and cannot be created: " . $dest . "\n"); exit(4); }
}
if (!is_writable($dest)) { fwrite(STDERR, "Destination directory is not writable: " . $dest . "\n"); exit(5); }
$zip = new ZipArchive();
$openRes = $zip->open($zipFile);
if ($openRes !== true) { fwrite(STDERR, "Cannot open zip (ZipArchive error code " . $openRes . "): " . $zipFile . "\n"); exit(6); }
if (!$zip->extractTo($dest)) {
    $status = method_exists($zip, "getStatusString") ? $zip->getStatusString() : "";
    $zip->close();
    fwrite(STDERR, "extractTo() failed for destination: " . $dest . ($status !== "" ? " (" . $status . ")" : "") . "\n");
    exit(7);
}
$zip->close();
@unlink(__FILE__);
echo "OK\n";
';
                try {
                    sshExecPhpHelper($sftp, $config, $scriptRemote, $script, 'Server-side extraction failed');
                    $done = true;
                } catch (Exception $e) {
                    $remoteErr = $e->getMessage();
                }
            }
            // Fallback: download the zip, extract locally, upload the contents.
            if (!$done) {
                try {
                    // SFTP-only hosts may close channels after rejecting the shell
                    // probe. Use a fresh transfer connection for the local fallback.
                    $sftp = sftpConnect($config);
                    extractZipLocally($sftp, $serverPath, $destPath);
                } catch (Exception $e) {
                    $msg = 'Extraction failed: ' . $e->getMessage();
                    if ($remoteErr !== null) {
                        $msg .= ' | Remote attempt also failed: ' . $remoteErr;
                    }
                    throw new Exception($msg);
                }
            }
            echo json_encode(['success' => true]);
            break;

        default:
            throw new Exception('Unknown action: ' . $action);
    }
} catch (Exception $e) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
}
