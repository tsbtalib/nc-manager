<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

use phpseclib3\Net\SFTP;

function ncmCheck(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}

function ncmOptions(array $args): array {
    $out = [];
    foreach ($args as $arg) {
        ncmCheck(str_starts_with($arg, '--'), 'Use --name=value arguments.');
        $parts = explode('=', substr($arg, 2), 2);
        ncmCheck(in_array($parts[0], ['help', 'doctor', 'project', 'method', 'apply', 'plan', 'offline', 'ref'], true), 'Unknown option: ' . $parts[0]);
        ncmCheck(!isset($out[$parts[0]]), 'Duplicate option: ' . $parts[0]);
        $out[$parts[0]] = $parts[1] ?? true;
    }
    foreach (['project', 'method', 'ref'] as $name) {
        if (isset($out[$name])) ncmCheck(is_string($out[$name]) && $out[$name] !== '', '--' . $name . ' needs a value.');
    }
    foreach (['help', 'doctor', 'apply', 'plan', 'offline'] as $name) {
        if (isset($out[$name])) ncmCheck($out[$name] === true, '--' . $name . ' is a flag, without a value.');
    }
    ncmCheck(!(isset($out['apply']) && (isset($out['plan']) || isset($out['offline']) || isset($out['doctor']))), '--apply cannot be combined with --plan, --offline or --doctor.');
    return $out;
}

function ncmRelative(string $path): string {
    ncmCheck($path !== '' && !preg_match('/[\x00-\x1f\x7f\\\\:]/', $path), 'Invalid relative path.');
    foreach (explode('/', $path) as $part) ncmCheck($part !== '' && $part !== '.' && $part !== '..', 'Unsafe relative path: ' . $path);
    return $path;
}

function ncmRemote(string $path): string {
    ncmCheck(str_starts_with($path, '/') && $path !== '/', 'Use an absolute server destination, never /.');
    ncmRelative(substr(rtrim($path, '/'), 1));
    return rtrim($path, '/');
}

function ncmExcluded(string $relative, array $project): bool {
    $parts = explode('/', $relative);
    // Infrastructure and repository metadata are never deployable.
    foreach ($parts as $part) if (in_array($part, ['.git', '.svn', '.codex', '.agents', 'node_modules'], true)) return true;
    if (in_array(basename($relative), ['AGENTS.md', '.DS_Store'], true)) return true;
    $protected = ['.env', '.env.*', 'config.php', 'uploads', 'storage', 'backups'];
    $allowed = in_array($relative, $project['include_protected'] ?? [], true);
    if (!$allowed) foreach ($parts as $part) foreach ($protected as $pattern) if (fnmatch($pattern, $part)) return true;
    foreach ($project['exclude'] ?? [] as $pattern) {
        if (fnmatch($pattern, $relative) || fnmatch($pattern, basename($relative))) return true;
    }
    return false;
}

function ncmManifest(string $root, array $project): array {
    ncmCheck(is_dir($root), 'Source directory does not exist: ' . $root);
    $root = realpath($root);
    $result = [];
    $walk = function ($dir, $prefix = '') use (&$walk, &$result, $project): void {
        $entries = scandir($dir);
        ncmCheck($entries !== false, 'Cannot read source directory.');
        foreach ($entries as $name) {
            if ($name === '.' || $name === '..') continue;
            $rel = ncmRelative($prefix . $name);
            $full = $dir . DIRECTORY_SEPARATOR . $name;
            // Walk protected directories to allow explicit individual files, but never follow links.
            if (is_link($full)) throw new RuntimeException('Source symlink is not supported: ' . $rel);
            if (is_dir($full)) {
                if (in_array($name, ['.git', '.svn', '.codex', '.agents', 'node_modules'], true)) continue;
                $walk($full, $rel . '/');
            } elseif (!ncmExcluded($rel, $project)) {
                ncmCheck(is_file($full) && is_readable($full), 'Cannot read source: ' . $rel);
                $hash = hash_file('sha256', $full);
                ncmCheck($hash !== false, 'Cannot hash source: ' . $rel);
                $result[$rel] = ['local' => $full, 'size' => filesize($full), 'sha256' => $hash];
            }
        }
    };
    $walk($root);
    ksort($result);
    ncmCheck(count($result) > 0, 'No deployable files after exclusions.');
    return $result;
}

function ncmRun(array $args): array {
    $pipes = [];
    $process = @proc_open($args, [0 => ['pipe', 'r'], 1 => ['file', $stdout = tempnam(sys_get_temp_dir(), 'ncm-out-'), 'w'], 2 => ['file', $stderr = tempnam(sys_get_temp_dir(), 'ncm-err-'), 'w']], $pipes, null, null, ['bypass_shell' => true]);
    try {
        ncmCheck(is_resource($process), 'Could not start command: ' . $args[0]);
        fclose($pipes[0]);
        $code = proc_close($process);
        return [$code, file_get_contents($stdout), file_get_contents($stderr)];
    } finally { @unlink($stdout); @unlink($stderr); }
}

function ncmAvailable(string $binary): bool {
    try { return ncmRun([$binary, '--version'])[0] === 0; } catch (Throwable $e) { return false; }
}

function ncmRemoveLocal(string $dir): void {
    // Only our freshly allocated temporary directories are accepted.
    $base = realpath(sys_get_temp_dir());
    ncmCheck(dirname($dir) === $base && str_starts_with(basename($dir), 'ncm-deploy-'), 'Refusing unexpected cleanup path.');
    $remove = function ($path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) $remove($path . DIRECTORY_SEPARATOR . $entry);
            ncmCheck(rmdir($path), 'Cannot clean temporary directory: ' . $path);
        } else {
            if (PHP_OS_FAMILY === 'Windows' && !is_link($path)) chmod($path, 0600);
            ncmCheck(unlink($path), 'Cannot clean temporary file: ' . $path);
        }
    };
    if (is_dir($dir)) $remove($dir);
}

function ncmTemp(): string {
    $dir = realpath(sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'ncm-deploy-' . bin2hex(random_bytes(10));
    ncmCheck(mkdir($dir, 0700), 'Cannot create temporary directory.');
    return $dir;
}

function ncmGitSnapshot(array $project, string $temp, ?string $override = null): array {
    $git = $project['git'] ?? [];
    $repo = realpath($git['repository'] ?? '');
    ncmCheck($repo !== false && is_dir($repo), 'Configure git.repository.');
    ncmRejectManager($repo);
    $ref = $override ?? ($git['ref'] ?? 'HEAD');
    ncmCheck(is_string($ref) && !str_starts_with($ref, '-') && !preg_match('/[\x00-\x1f]/', $ref), 'Invalid Git ref.');
    [$code, $commit] = ncmRun(['git', '-C', $repo, 'rev-parse', '--verify', '--end-of-options', $ref . '^{commit}']);
    $commit = trim($commit);
    ncmCheck($code === 0 && preg_match('/^[a-f0-9]{40,64}$/', $commit), 'Git ref cannot be resolved to a commit.');
    [$code, $tree] = ncmRun(['git', '-C', $repo, 'ls-tree', '-r', $commit]);
    ncmCheck($code === 0 && !preg_match('/^(120000|160000) /m', $tree), 'Git snapshot contains symlinks or submodules; prepare standalone build output instead.');
    $archive = $temp . '/commit.zip';
    ncmCheck(ncmRun(['git', '-C', $repo, 'archive', '--format=zip', '--output=' . $archive, $commit])[0] === 0, 'git archive failed.');
    $zip = new ZipArchive();
    ncmCheck($zip->open($archive) === true, 'Cannot open Git archive.');
    for ($i = 0; $i < $zip->numFiles; $i++) ncmRelative(rtrim($zip->getNameIndex($i), '/'));
    $out = $temp . '/snapshot';
    ncmCheck(mkdir($out) && $zip->extractTo($out), 'Cannot extract Git snapshot.');
    $zip->close();
    $sub = trim($git['subdirectory'] ?? '', '/');
    if ($sub !== '') $out .= '/' . ncmRelative($sub);
    ncmCheck(is_dir($out), 'Configured Git subdirectory is not present in this commit.');
    return [$out, $commit];
}

function ncmConnect(array $config): SFTP {
    ncmCheck(($config['type'] ?? '') === 'ssh', 'The deployment CLI requires the existing SSH/SFTP connection.');
    $sftp = new SFTP($config['host'], (int)$config['port'], 30);
    $key = $sftp->getServerPublicHostKey();
    ncmCheck(is_string($key) && $key !== '', 'Cannot retrieve SSH host key.');
    $pinPath = __DIR__ . '/host-keys.json';
    $pins = is_file($pinPath) ? json_decode(file_get_contents($pinPath), true, 512, JSON_THROW_ON_ERROR) : [];
    $identity = $config['host'] . ':' . $config['port'];
    if (isset($pins[$identity])) ncmCheck(hash_equals($pins[$identity], $key), 'SSH host key changed. Verify the server before updating the local pin.');
    ncmCheck($sftp->login($config['user'], $config['pass']), 'SFTP login failed.');
    if (!isset($pins[$identity])) {
        // TOFU for the user's existing saved connection; subsequent runs enforce this pin.
        $pins[$identity] = $key;
        ncmCheck(file_put_contents($pinPath, json_encode($pins, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), LOCK_EX) !== false, 'Cannot save SSH host key pin.');
        echo "Pinned host key on first successful connection (trust on first use).\n";
    }
    $sftp->setTimeout(300);
    return $sftp;
}

function ncmCapabilities($sftp): array {
    $sftp->setTimeout(15);
    try {
        $result = $sftp->exec('printf "NCM_SHELL_OK\\n"; command -v unzip >/dev/null 2>&1 && printf "NCM_UNZIP_OK\\n"; command -v rsync >/dev/null 2>&1 && printf "NCM_RSYNC_OK\\n"; true');
    } catch (Throwable $e) { $result = false; }
    finally { $sftp->setTimeout(300); }
    return ['shell' => is_string($result) && str_contains($result, 'NCM_SHELL_OK'), 'unzip' => is_string($result) && str_contains($result, 'NCM_UNZIP_OK'), 'rsync' => is_string($result) && str_contains($result, 'NCM_RSYNC_OK')];
}

function ncmRejectManager(string $source): void {
    $manager = strtolower(str_replace('\\', '/', realpath(__DIR__ . '/../..'))) . '/';
    $source = strtolower(rtrim(str_replace('\\', '/', $source), '/')) . '/';
    ncmCheck(!str_starts_with($source, $manager) && !str_starts_with($manager, $source), 'Never deploy the manager itself or a directory containing it.');
}

function ncmShellQuote(string $value): string {
    // Remote server is POSIX even when this CLI runs on Windows.
    ncmCheck(!str_contains($value, "\0"), 'NUL in remote command argument.');
    return "'" . str_replace("'", "'\\''", $value) . "'";
}

function ncmSafeRemote($sftp, string $path, bool $file = false): void {
    $segments = explode('/', ltrim($path, '/'));
    $current = '';
    foreach ($segments as $i => $segment) {
        $current .= '/' . $segment;
        $stat = $sftp->lstat($current);
        if ($stat === false) continue;
        $type = $stat['mode'] & 0170000;
        ncmCheck($type !== 0120000, 'Remote symlink refused: ' . $current);
        $isLastFile = $file && $i === count($segments) - 1;
        ncmCheck($type === ($isLastFile ? 0100000 : 0040000), 'Remote file/directory type conflict: ' . $current);
    }
}

function ncmRemoteHash($sftp, string $path): string {
    $ctx = hash_init('sha256');
    // Bundled phpseclib returns an empty string after a successful callback read.
    $result = $sftp->get($path, function ($chunk) use ($ctx) { hash_update($ctx, $chunk); });
    ncmCheck($result !== false, 'Cannot verify remote file: ' . $path);
    return hash_final($ctx);
}

function ncmChanged($sftp, string $remote, array $manifest): array {
    $changed = [];
    foreach ($manifest as $rel => $item) {
        $target = $remote . '/' . $rel;
        ncmSafeRemote($sftp, $target, true);
        $stat = $sftp->stat($target);
        if ($stat === false || $stat['size'] !== $item['size'] || ncmRemoteHash($sftp, $target) !== $item['sha256']) $changed[$rel] = $item;
    }
    return $changed;
}

function ncmChoose(string $method, array $caps, int $count, bool $rsyncReady): string {
    ncmCheck(in_array($method, ['auto', 'sftp', 'zip', 'rsync', 'git'], true), 'Method must be auto, sftp, zip, rsync or git.');
    if ($method === 'auto' || $method === 'git') {
        if ($count >= 100 && $caps['shell'] && $caps['rsync'] && $rsyncReady) return 'rsync';
        if ($count >= 100 && $caps['shell'] && $caps['unzip'] && class_exists('ZipArchive')) return 'zip';
        return 'sftp';
    }
    if ($method === 'zip') ncmCheck($caps['shell'] && $caps['unzip'] && class_exists('ZipArchive'), 'ZIP requires shell access, server unzip and local ZipArchive. Use sftp instead.');
    if ($method === 'rsync') ncmCheck($caps['shell'] && $caps['rsync'] && $rsyncReady, 'rsync requires local/server rsync, and configured SSH key + known_hosts. Use sftp instead.');
    return $method;
}

function ncmSftpUpload($sftp, string $remote, array $changed): void {
    foreach ($changed as $rel => $item) {
        $target = $remote . '/' . $rel;
        if (!$sftp->is_dir(dirname($target))) ncmCheck($sftp->mkdir(dirname($target), 0755, true), 'Cannot create remote parent: ' . $rel);
        ncmCheck($sftp->put($target, $item['local'], SFTP::SOURCE_LOCAL_FILE), 'Upload failed: ' . $rel);
        echo 'Uploaded ' . $rel . PHP_EOL;
    }
}

function ncmZipUpload($sftp, string $remote, array $changed, string $temp): void {
    $archive = $temp . '/deployment.zip';
    $zip = new ZipArchive();
    ncmCheck($zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true, 'Cannot create deployment ZIP.');
    foreach ($changed as $rel => $item) ncmCheck($zip->addFile($item['local'], $rel), 'Cannot add ZIP member: ' . $rel);
    ncmCheck($zip->close(), 'Cannot finish ZIP.');
    $stage = '/tmp/ncm-deploy-' . bin2hex(random_bytes(16));
    ncmCheck($sftp->mkdir($stage, 0700), 'Cannot create private temporary upload directory.');
    try {
        ncmCheck($sftp->chmod(0700, $stage) !== false, 'Cannot protect temporary upload directory.');
        ncmCheck($sftp->put($stage . '/deployment.zip', $archive, SFTP::SOURCE_LOCAL_FILE), 'ZIP upload failed.');
        $command = 'unzip -oq ' . ncmShellQuote($stage . '/deployment.zip') . ' -d ' . ncmShellQuote($remote);
        $sftp->exec($command);
        ncmCheck($sftp->getExitStatus() === 0, 'Remote extraction failed; deployment may be partial.');
    } finally {
        if ($sftp->file_exists($stage . '/deployment.zip') && !$sftp->delete($stage . '/deployment.zip', false)) fwrite(STDERR, 'Temporary archive cleanup failed: ' . $stage . PHP_EOL);
        if (!$sftp->rmdir($stage)) fwrite(STDERR, 'Temporary directory cleanup failed: ' . $stage . PHP_EOL);
    }
}

function ncmRsyncArgs(array $config, array $settings, string $stage, string $remote): array {
    foreach (['host', 'user'] as $field) ncmCheck(preg_match('/^[a-zA-Z0-9_.-]+$/', $config[$field]) === 1 && $config[$field][0] !== '-', 'Unsupported SSH ' . $field);
    $port = (int)$config['port'];
    ncmCheck($port > 0 && $port <= 65535, 'Invalid SSH port.');
    // rsync parses -e itself: quote its SSH arguments without invoking a local shell.
    $quote = function ($value) { ncmCheck(!preg_match('/[\x00-\x1f\x7f\'"]/', $value), 'Unsupported quote/control character in rsync setting.'); return '"' . str_replace('\\', '/', $value) . '"'; };
    $path = function ($value) use ($settings) {
        $value = str_replace('\\', '/', $value);
        if (($settings['path_style'] ?? (PHP_OS_FAMILY === 'Windows' ? 'msys' : 'native')) === 'msys' && preg_match('/^([A-Za-z]):\/(.*)$/', $value, $match)) return '/' . strtolower($match[1]) . '/' . $match[2];
        return $value;
    };
    $ssh = $quote($path($settings['ssh_binary'] ?? 'ssh')) . ' -p ' . $port . ' -o BatchMode=yes -o StrictHostKeyChecking=yes -o ConnectTimeout=20 -o IdentitiesOnly=yes -o ' . $quote('UserKnownHostsFile=' . $path($settings['known_hosts'])) . ' -i ' . $quote($path($settings['identity_file']));
    return [$settings['binary'] ?? 'rsync', '-r', '--checksum', '--omit-dir-times', '--no-perms', '--no-owner', '--no-group', '--protect-args', '--timeout=120', '-e', $ssh, '--', $path($stage) . '/', $config['user'] . '@' . $config['host'] . ':' . $remote . '/'];
}

function ncmRsyncUpload(array $config, array $settings, string $remote, array $changed, string $temp): void {
    $stage = $temp . '/rsync';
    ncmCheck(mkdir($stage), 'Cannot create rsync source staging directory.');
    foreach ($changed as $rel => $item) {
        $file = $stage . '/' . $rel;
        if (!is_dir(dirname($file))) ncmCheck(mkdir(dirname($file), 0700, true), 'Cannot stage directory.');
        ncmCheck(copy($item['local'], $file), 'Cannot stage file: ' . $rel);
    }
    [$code, $out, $err] = ncmRun(ncmRsyncArgs($config, $settings, $stage, $remote));
    ncmCheck($code === 0, 'rsync failed (exit ' . $code . '): ' . trim($err) . '. No fallback after a failed write; inspect partial deployment.');
}

function ncmMain(array $args): void {
    $options = ncmOptions($args);
    if (isset($options['help']) || !$options) {
        echo "NC Manager deployment (CLI only)\n--doctor [--offline]\n--project=NAME [--method=auto|sftp|zip|rsync|git] [--ref=COMMIT] [--plan|--offline|--apply]\nDefault is a read-only plan. --apply replaces files without server backups or deleting extra files.\nProfiles: app/deploy/projects.json (copy projects.example.json and edit).\n";
        return;
    }
    $projectsPath = __DIR__ . '/projects.json';
    $project = [];
    if (isset($options['project'])) {
        ncmCheck(is_file($projectsPath), 'Create projects.json from projects.example.json and set a verified source/destination.');
        $profiles = json_decode(file_get_contents($projectsPath), true, 512, JSON_THROW_ON_ERROR);
        $project = $profiles['projects'][$options['project']] ?? null;
        ncmCheck(is_array($project), 'Unknown project.');
    }
    $rsync = $project['rsync'] ?? [];
    $rsyncReady = isset($rsync['identity_file'], $rsync['known_hosts']) && is_file($rsync['identity_file']) && is_file($rsync['known_hosts']) && ncmAvailable($rsync['binary'] ?? 'rsync');
    if (isset($options['doctor'])) {
        $report = ['local_zip' => class_exists('ZipArchive'), 'local_git' => ncmAvailable('git'), 'local_rsync' => ncmAvailable($rsync['binary'] ?? 'rsync'), 'rsync_profile_ready' => $rsyncReady];
        if (!isset($options['offline'])) {
            $config = require __DIR__ . '/../config.php';
            $sftp = ncmConnect($config);
            $report += ncmCapabilities($sftp);
            $report['sftp_listing'] = $sftp->rawlist('.') !== false;
        }
        echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
        return;
    }
    ncmCheck(isset($options['project']), 'Specify --project=NAME.');
    $method = $options['method'] ?? ($project['method'] ?? 'auto');
    ncmCheck(in_array($method, ['auto', 'sftp', 'zip', 'rsync', 'git'], true), 'Unknown deployment method.');
    ncmCheck(!isset($options['ref']) || $method === 'git', '--ref only applies to method=git.');
    $remote = ncmRemote($project['remote'] ?? '');
    $temp = ncmTemp();
    $lock = null;
    try {
        $commit = null;
        if ($method === 'git') {
            ncmCheck(class_exists('ZipArchive'), 'Git snapshots require local ZipArchive.');
            [$source, $commit] = ncmGitSnapshot($project, $temp, $options['ref'] ?? null);
        } else {
            $source = realpath($project['source'] ?? '');
            ncmCheck($source !== false && is_dir($source), 'Configure an existing source directory.');
        }
        ncmRejectManager($source);
        $manifest = ncmManifest($source, $project);
        $plan = ['project' => $options['project'], 'requested_method' => $method, 'source' => $source, 'remote' => $remote, 'commit' => $commit, 'files' => count($manifest), 'server_backups' => false, 'delete_extra_files' => false];
        if (isset($options['offline'])) {
            $plan['mode'] = 'offline manifest; server capabilities and differences not checked';
            $plan['paths'] = array_keys($manifest);
            echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
            return;
        }
        $config = require __DIR__ . '/../config.php';
        // One local lock per destination prevents simultaneous writers from this manager.
        $lock = fopen(__DIR__ . '/deployment-' . hash('sha256', $config['host'] . ':' . $config['port'] . ':' . $remote) . '.lock', 'c');
        ncmCheck($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'Another deployment/plan is using this destination.');
        $sftp = ncmConnect($config);
        ncmSafeRemote($sftp, $remote);
        ncmCheck($sftp->is_dir($remote), 'Destination must already exist and be verified as the intended website root.');
        $home = $sftp->realpath('.');
        ncmCheck($home === false || rtrim($home, '/') !== $remote, 'The account home is not a website deployment destination.');
        $caps = $method === 'sftp' ? ['shell' => false, 'unzip' => false, 'rsync' => false] : ncmCapabilities($sftp);
        $changed = ncmChanged($sftp, $remote, $manifest);
        $selected = ncmChoose($method, $caps, count($changed), $rsyncReady);
        $plan += ['selected_transport' => $selected, 'changed' => count($changed), 'unchanged' => count($manifest) - count($changed), 'paths' => array_keys($changed), 'mode' => isset($options['apply']) ? 'apply' : 'read-only plan'];
        echo json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        if (!isset($options['apply']) || !$changed) return;
        // Freeze reviewed inputs locally, so a source edit cannot alter a transfer mid-run.
        $frozen = $temp . '/files';
        ncmCheck(mkdir($frozen), 'Cannot stage source files.');
        foreach ($changed as $rel => &$item) {
            $local = $frozen . '/' . $rel;
            if (!is_dir(dirname($local))) ncmCheck(mkdir(dirname($local), 0700, true), 'Cannot stage source directory.');
            ncmCheck(copy($item['local'], $local) && hash_file('sha256', $local) === $item['sha256'], 'Source changed during planning; rerun before uploading.');
            $item['local'] = $local;
        }
        unset($item);
        if ($selected === 'sftp') ncmSftpUpload($sftp, $remote, $changed);
        elseif ($selected === 'zip') ncmZipUpload($sftp, $remote, $changed, $temp);
        else ncmRsyncUpload($config, $rsync, $remote, $changed, $temp);
        $sftp->clearStatCache();
        foreach ($changed as $rel => $item) ncmCheck(ncmRemoteHash($sftp, $remote . '/' . $rel) === $item['sha256'], 'Post-upload hash mismatch: ' . $rel . '; deployment is incomplete.');
        echo 'SUCCESS: ' . count($changed) . " files replaced and SHA-256 verified; no server backup created.\n";
        if (!empty($project['url'])) echo 'Next: verify the live application at ' . $project['url'] . PHP_EOL;
    } finally {
        if (is_resource($lock)) { flock($lock, LOCK_UN); fclose($lock); }
        ncmRemoveLocal($temp);
    }
}
