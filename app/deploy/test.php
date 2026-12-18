<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../phpseclib/autoload.php';
require __DIR__ . '/lib.php';
$checks = 0;
function checkTest(bool $ok, string $label): void {
    global $checks;
    if (!$ok) throw new RuntimeException('TEST FAILED: ' . $label);
    $checks++;
}
function rejects(callable $fn, string $label): void {
    try { $fn(); } catch (Throwable $e) { checkTest(true, $label); return; }
    checkTest(false, $label);
}
// In-memory server: no connection or hosting mutation is performed by these tests.
class TestRemote {
    public array $files = [];
    public array $dirs = ['/' => true, '/site' => true];
    public array $links = [];
    public array $commands = [];
    public bool $failUpload = false;
    public bool $failExtract = false;
    public function lstat($path) {
        if (isset($this->links[$path])) return ['mode' => 0120777, 'size' => 0];
        if (isset($this->dirs[$path])) return ['mode' => 0040755, 'size' => 0];
        return isset($this->files[$path]) ? ['mode' => 0100644, 'size' => strlen($this->files[$path])] : false;
    }
    public function stat($path) { return $this->lstat($path); }
    public function get($path, $callback) { if (!isset($this->files[$path])) return false; $callback($this->files[$path]); return ''; }
    public function is_dir($path) { return isset($this->dirs[$path]); }
    public function mkdir($path, $mode = 0755, $recursive = false) { $this->dirs[$path] = true; return true; }
    public function chmod($mode, $path) { return $mode; }
    public function put($path, $local, $mode) { if ($this->failUpload) return false; $this->files[$path] = file_get_contents($local); return true; }
    public function file_exists($path) { return isset($this->files[$path]); }
    public function delete($path, $recursive) { unset($this->files[$path]); return true; }
    public function rmdir($path) { unset($this->dirs[$path]); return true; }
    public function exec($command) {
        $this->commands[] = $command;
        if ($this->failExtract) return false;
        foreach ($this->files as $path => $data) if (str_ends_with($path, '/deployment.zip')) {
            $tmp = tempnam(sys_get_temp_dir(), 'ncm-test-zip-');
            file_put_contents($tmp, $data);
            $zip = new ZipArchive();
            $zip->open($tmp);
            for ($i = 0; $i < $zip->numFiles; $i++) $this->files['/site/' . $zip->getNameIndex($i)] = $zip->getFromIndex($i);
            $zip->close();
            unlink($tmp);
        }
        return '';
    }
    public function getExitStatus() { return $this->failExtract ? 1 : 0; }
}

$temp = ncmTemp();
try {
    foreach (['../bad', '/absolute', 'a//b', 'C:/bad', 'a\\b', "a\nb"] as $bad) rejects(fn() => ncmRelative($bad), 'reject unsafe relative path');
    rejects(fn() => ncmRemote('/'), 'reject server root');
    rejects(fn() => ncmOptions(['--apply', '--offline']), 'offline cannot apply');
    rejects(fn() => ncmOptions(['--apply=false']), 'no ambiguous apply value');
    rejects(fn() => ncmOptions(['--mystery']), 'reject unknown option');
    rejects(fn() => ncmRejectManager(realpath(__DIR__ . '/../..')), 'manager cannot deploy itself');
    checkTest(ncmShellQuote("a'b\$c") === "'a'\\''b\$c'", 'remote shell quoting is POSIX on Windows');
    $source = $temp . '/source';
    mkdir($source);
    mkdir($source . '/assets');
    mkdir($source . '/uploads');
    mkdir($source . '/.git');
    foreach (['index.html' => 'new', 'assets/main.css' => 'css', '.env' => 'secret', 'config.php' => 'private', 'uploads/photo.txt' => 'keep', '.git/config' => 'private', 'debug.map' => 'map'] as $rel => $data) file_put_contents($source . '/' . $rel, $data);
    $manifest = ncmManifest($source, ['exclude' => ['*.map']]);
    checkTest(array_keys($manifest) === ['assets/main.css', 'index.html'], 'manifest preserves layout and excludes secrets/persistent data/metadata');
    checkTest(!ncmExcluded('uploads/photo.txt', ['include_protected' => ['uploads/photo.txt']]), 'protected file opt-in is exact');
    checkTest(ncmExcluded('uploads/other.txt', ['include_protected' => ['uploads/photo.txt']]), 'opt-in does not widen to whole folder');
    $none = ['shell' => false, 'unzip' => false, 'rsync' => false];
    $all = ['shell' => true, 'unzip' => true, 'rsync' => true];
    checkTest(ncmChoose('auto', $none, 500, false) === 'sftp', 'auto works without shell');
    checkTest(ncmChoose('auto', $all, 5, true) === 'sftp', 'small transfer uses SFTP');
    checkTest(ncmChoose('auto', $all, 500, false) === 'zip', 'large transfer uses ZIP when available');
    checkTest(ncmChoose('auto', $all, 500, true) === 'rsync', 'large transfer uses configured rsync');
    checkTest(ncmChoose('git', $none, 5, false) === 'sftp', 'Git commits can deploy without server shell');
    rejects(fn() => ncmChoose('zip', $none, 5, false), 'explicit unavailable ZIP fails');
    rejects(fn() => ncmChoose('rsync', $all, 5, false), 'explicit unconfigured rsync fails');
    $remote = new TestRemote();
    $remote->files = ['/site/index.html' => 'old', '/site/keep.txt' => 'unrelated', '/site/.env' => 'production'];
    $remote->dirs['/site/assets'] = true;
    $remote->files['/site/assets/main.css'] = 'css';
    $changed = ncmChanged($remote, '/site', $manifest);
    checkTest(array_keys($changed) === ['index.html'], 'same-size changed content detected; identical file skipped');
    checkTest($remote->files['/site/index.html'] === 'old', 'planning does not mutate');
    ob_start();
    ncmSftpUpload($remote, '/site', $changed);
    ob_end_clean();
    checkTest(ncmRemoteHash($remote, '/site/index.html') === hash('sha256', 'new'), 'SFTP replacement verifies content');
    checkTest($remote->files['/site/keep.txt'] === 'unrelated' && $remote->files['/site/.env'] === 'production', 'unrelated files and production secrets preserved');
    checkTest(ncmChanged($remote, '/site', $manifest) === [], 'repeat deployment is a no-op');
    $remote->links['/site/assets'] = true;
    rejects(fn() => ncmChanged($remote, '/site', $manifest), 'remote symlink ancestor refused');
    unset($remote->links['/site/assets']);
    $remote->failUpload = true;
    rejects(fn() => ncmSftpUpload($remote, '/site', $changed), 'failed upload cannot report success');
    $remote->failUpload = false;
    $remote->files['/site/index.html'] = 'old';
    ncmZipUpload($remote, '/site', $changed, $temp);
    checkTest($remote->files['/site/index.html'] === 'new', 'ZIP contains only deployment-relative changed files');
    checkTest(count(array_filter(array_keys($remote->files), fn($p) => str_starts_with($p, '/tmp/'))) === 0, 'ZIP archive cleaned up');
    checkTest(count(array_filter(array_keys($remote->dirs), fn($p) => str_starts_with($p, '/tmp/'))) === 0, 'ZIP staging directory cleaned up');
    $remote->failExtract = true;
    rejects(fn() => ncmZipUpload($remote, '/site', $changed, $temp), 'ZIP extraction error detected');
    checkTest(count(array_filter(array_keys($remote->files), fn($p) => str_starts_with($p, '/tmp/'))) === 0, 'ZIP cleaned after failed extraction');
    $args = ncmRsyncArgs(['host' => 'host.example', 'user' => 'user', 'port' => 21098], ['identity_file' => 'C:/keys/key', 'known_hosts' => 'C:/keys/hosts', 'path_style' => 'msys'], 'C:/staged files', '/site');
    checkTest($args[count($args) - 2] === '/c/staged files/', 'Windows rsync source is a local MSYS path');
    checkTest(!in_array('--delete', $args) && !in_array('--backup', $args), 'rsync does not delete extras or create backups');
    checkTest(str_contains(implode(' ', $args), 'StrictHostKeyChecking=yes') && str_contains(implode(' ', $args), 'BatchMode=yes'), 'rsync requires known host and unattended key auth');
    $repo = $temp . '/repo';
    mkdir($repo);
    ncmCheck(ncmRun(['git', 'init', $repo])[0] === 0, 'Cannot initialize Git fixture.');
    file_put_contents($repo . '/index.html', 'committed');
    ncmRun(['git', '-C', $repo, 'add', 'index.html']);
    ncmCheck(ncmRun(['git', '-C', $repo, '-c', 'user.name=Deployment Test', '-c', 'user.email=test@example.invalid', 'commit', '-m', 'fixture'])[0] === 0, 'Cannot commit Git fixture.');
    file_put_contents($repo . '/index.html', 'uncommitted');
    [$snapshot, $commit] = ncmGitSnapshot(['git' => ['repository' => $repo]], $temp);
    checkTest(file_get_contents($snapshot . '/index.html') === 'committed', 'Git deploys exact commit, excluding working edits');
    checkTest(strlen($commit) === 40 || strlen($commit) === 64, 'Git commit recorded');
    rejects(fn() => ncmGitSnapshot(['git' => ['repository' => $repo]], $temp, '--bad'), 'Git ref cannot inject options');
    echo "PASS: $checks deployment checks; no live server writes.\n";
} finally { ncmRemoveLocal($temp); }
