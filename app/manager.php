<?php
session_start();
$configFile = __DIR__ . '/config.php';
$config = [];
$hasStored = false;

if (file_exists($configFile)) {
    $config = require $configFile;
    if (!empty($config['host']) && !empty($config['user'])) {
        $hasStored = true;
    }
}

$connected = isset($_GET['connected']) && $_GET['connected'] === '1';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_setup'])) {
    $newConfig = [
        'type'     => $_POST['type'] ?? 'ftp',
        'host'     => $_POST['host'] ?? '',
        'port'     => (int) ($_POST['port'] ?? 21),
        'user'     => $_POST['user'] ?? '',
        'pass'     => $_POST['pass'] ?? '',
        'passive'  => isset($_POST['passive']),
        'timeout'  => 30,
        'base_dir' => $_POST['base_dir'] ?? '/',
    ];
    $code = "<?php\nreturn " . var_export($newConfig, true) . ";\n";
    file_put_contents($configFile, $code);
    header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?') . '?connected=1');
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NC Manager</title>
    <link rel="stylesheet" href="app/assets/css/style.css">
</head>
<body>
<?php if (!$connected): ?>
<div class="setup-screen">
    <form class="setup-box" method="POST">
        <h1>NC Manager</h1>
        <p>Connect to your Namecheap hosting via FTP or SSH/SFTP.</p>
        <?php if ($hasStored): ?>
        <div class="message success" style="margin-bottom:12px;">&#128204; Saved credentials found. Click "Connect" to log in.</div>
        <?php endif; ?>
        <div class="form-group">
            <label>Connection Type</label>
            <select name="type" id="setupType" style="width:100%;padding:10px 12px;background:var(--bg-input);border:1px solid var(--border);border-radius:4px;color:var(--text);font-size:14px;" onchange="onTypeChange(this)">
                <option value="ftp" <?php echo ($config['type'] ?? 'ftp') === 'ftp' ? 'selected' : ''; ?>>FTP (File Transfer Protocol)</option>
                <option value="ssh" <?php echo ($config['type'] ?? '') === 'ssh' ? 'selected' : ''; ?>>SSH / SFTP (Secure, Recommended)</option>
            </select>
        </div>
        <div id="setupMsg" class="message"></div>
        <div class="form-group">
            <label>Server Host</label>
            <input type="text" name="host" id="setupHost" value="<?php echo htmlspecialchars($config['host'] ?? ''); ?>" placeholder="ftp.yourdomain.com or server IP" required>
        </div>
        <div class="form-row">
            <div class="form-group">
                <label>Port</label>
                <input type="number" name="port" id="setupPort" value="<?php echo (int) ($config['port'] ?? 21); ?>" required>
            </div>
            <div class="form-group">
                <label>Base Directory</label>
                <input type="text" name="base_dir" id="setupBase" value="<?php echo htmlspecialchars($config['base_dir'] ?? '/'); ?>" placeholder="/public_html">
            </div>
        </div>
        <div class="form-group">
            <label>Username</label>
            <input type="text" name="user" id="setupUser" value="<?php echo htmlspecialchars($config['user'] ?? ''); ?>" placeholder="cPanel/FTP username" required>
        </div>
        <div class="form-group">
            <label>Password</label>
            <input type="password" name="pass" id="setupPass" value="<?php echo htmlspecialchars($config['pass'] ?? ''); ?>" placeholder="cPanel/FTP password" required>
        </div>
        <label class="checkbox-wrap">
            <input type="checkbox" name="passive" id="setupPassive" <?php echo ($config['passive'] ?? true) ? 'checked' : ''; ?>>
            <span>Use passive mode (recommended)</span>
        </label>
        <button type="button" class="btn btn-secondary" onclick="testConnection()">Test Connection</button>
        <button type="submit" name="save_setup" class="btn btn-primary">Save &amp; Connect</button>
    </form>
</div>
<script>
function onTypeChange(sel) {
    const port = document.querySelector('input[name="port"]');
    if (sel.value === 'ssh') { port.value = '21098'; }
    else { port.value = '21'; }
}
async function testConnection() {
    const form = document.querySelector('.setup-box');
    const msg = document.getElementById('setupMsg');
    const btn = form.querySelector('.btn-secondary');
    const data = new FormData(form);
    btn.disabled = true;
    btn.textContent = 'Testing...';
    try {
        const res = await fetch('app/api.php?action=test', { method: 'POST', body: data });
        const json = await res.json();
        msg.className = 'message ' + (json.success ? 'success' : 'error');
        msg.textContent = json.success ? 'Connection successful!' : (json.error || 'Connection failed.');
    } catch (e) {
        msg.className = 'message error';
        msg.textContent = e.message;
    }
    btn.disabled = false;
    btn.textContent = 'Test Connection';
}
</script>
<?php else: ?>
<div class="app">
    <div class="topbar">
        <div class="logo">&#128193; NC Manager</div>
        <div class="status"><?php echo strtoupper($config['type'] ?? 'FTP'); ?> &bull; Connected to <?php echo htmlspecialchars($config['host']); ?></div>
    </div>
    <div class="toolbar">
        <button class="btn btn-primary" id="btnRefresh">&#128260; Refresh</button>
        <button class="btn btn-primary" id="btnMkdir">&#128194; New Folder</button>
        <button class="btn btn-primary" id="btnUpload">&#11014; Upload</button>
        <div class="sep"></div>
        <button class="btn btn-danger" id="btnBulkDelete" disabled>&#128465; Delete</button>
        <button class="btn btn-primary" id="btnBulkCopy" disabled>&#128203; Copy</button>
        <button class="btn btn-primary" id="btnBulkMove" disabled>&#128204; Move</button>
        <button class="btn btn-primary" id="btnBulkChmod" disabled>&#128273; Permissions</button>
        <button class="btn btn-primary" id="btnCompress" disabled>&#128230; Compress</button>
        <button class="btn btn-secondary" id="btnSelectAll" style="display:none;">&#9745; All</button>
        <button class="btn btn-secondary" id="btnClearSel" style="display:none;">&#10060; Clear</button>
        <div class="sep"></div>
        <button class="btn btn-danger" id="btnDelete" disabled>&#128465; Delete</button>
        <button class="btn btn-primary" id="btnRename" disabled>&#9999; Rename</button>
        <button class="btn btn-primary" id="btnEdit" disabled>&#128221; Edit</button>
        <button class="btn btn-primary" id="btnDownload" disabled>&#11015; Download</button>
        <button class="btn btn-primary" id="btnExtract" disabled>&#128230; Extract</button>
        <div class="sep"></div>
        <div class="sel-info" id="selInfo" style="display:none; font-size:12px; color:var(--text-muted); white-space:nowrap;"></div>
        <div class="sep" id="selInfoSep" style="display:none;"></div>
        <label class="checkbox-wrap" style="margin:0;gap:4px;padding:0 6px;font-size:12px;">
            <input type="checkbox" id="chkHidden" style="width:16px;height:16px;">
            <span>Show hidden</span>
        </label>
    </div>
    <div class="breadcrumb" id="breadcrumb">&#127968; Root</div>
    <div class="main" id="mainArea">
        <div class="drop-overlay" id="dropOverlay">
            <div class="drop-msg">&#128194; Drop files here to upload</div>
        </div>
        <div class="content">
            <div class="busy-overlay" id="busyOverlay" style="display:none;">
                <div class="busy-spinner"></div>
                <div class="busy-text">Processing...</div>
            </div>
            <table class="file-table" id="fileTable">
                <thead>
                    <tr>
                        <th style="width:32px;"><input type="checkbox" id="chkSelectAll" title="Select all"></th>
                        <th data-sort="name">Name</th>
                        <th data-sort="size">Size</th>
                        <th data-sort="date">Modified</th>
                        <th data-sort="perms">Permissions</th>
                    </tr>
                </thead>
                <tbody></tbody>
            </table>
        </div>
        <div class="transfer-panel" id="transferPanel">
            <div class="tp-header">
                <span>Transfers</span>
                <button class="tp-clear" onclick="clearTransferLog()" title="Clear log">&#128465;</button>
            </div>
            <div class="tp-list" id="transferList"></div>
        </div>
    </div>
    <div class="statusbar" id="statusText">Ready</div>
</div>

<!-- Upload Modal -->
<div class="modal-overlay" id="uploadModal">
    <div class="modal">
        <div class="modal-header">Upload Files <button class="modal-close" onclick="closeUpload()">&times;</button></div>
        <div class="modal-body">
            <div class="drop-zone" id="uploadDrop">
                <div class="icon">&#11014;</div>
                <div>Click or drag files / folders here</div>
                <div class="hint">Folders are uploaded recursively</div>
            </div>
            <input type="file" class="file-input" id="uploadFiles" multiple webkitdirectory directory>
            <div id="uploadList" style="margin-top:12px;"></div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" id="uploadCancel">Cancel</button>
            <button class="btn btn-primary" id="uploadConfirm">Upload</button>
        </div>
    </div>
</div>

<!-- New Folder Modal -->
<div class="modal-overlay" id="mkdirModal">
    <div class="modal">
        <div class="modal-header">New Folder <button class="modal-close" onclick="closeMkdir()">&times;</button></div>
        <div class="modal-body">
            <div class="form-group">
                <label>Folder Name</label>
                <input type="text" id="mkdirName" placeholder="newfolder">
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" id="mkdirCancel">Cancel</button>
            <button class="btn btn-primary" id="mkdirConfirm">Create</button>
        </div>
    </div>
</div>

<!-- Rename Modal -->
<div class="modal-overlay" id="renameModal">
    <div class="modal">
        <div class="modal-header">Rename <button class="modal-close" onclick="closeRename()">&times;</button></div>
        <div class="modal-body">
            <div class="form-group">
                <label>Current Name</label>
                <input type="text" id="renameOld" readonly>
            </div>
            <div class="form-group">
                <label>New Name</label>
                <input type="text" id="renameNew">
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" id="renameCancel">Cancel</button>
            <button class="btn btn-primary" id="renameConfirm">Rename</button>
        </div>
    </div>
</div>

<!-- Edit Modal -->
<div class="modal-overlay" id="editModal">
    <div class="modal full">
        <div class="modal-header"><span id="editTitle">Edit File</span> <button class="modal-close" onclick="closeEdit()">&times;</button></div>
        <div class="modal-body">
            <input type="hidden" id="editPath">
            <textarea class="code" id="editContent" spellcheck="false"></textarea>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" id="editCancel">Cancel</button>
            <button class="btn btn-primary" id="editSave">Save Changes</button>
        </div>
    </div>
</div>

<!-- Destination Modal (Copy / Move) -->
<div class="modal-overlay" id="destModal">
    <div class="modal">
        <div class="modal-header"><span id="destTitle">Copy to</span> <button class="modal-close" onclick="closeDest()">&times;</button></div>
        <div class="modal-body">
            <div class="form-group">
                <label>Destination folder</label>
                <input type="text" id="destPath" value="/" placeholder="/public_html">
                <div style="font-size:12px;color:var(--text-muted);margin-top:4px;">Enter a folder path, e.g. /public_html or /backup</div>
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeDest()">Cancel</button>
            <button class="btn btn-primary" id="destConfirm">Confirm</button>
        </div>
    </div>
</div>

<!-- Permissions Modal -->
<div class="modal-overlay" id="chmodModal">
    <div class="modal">
        <div class="modal-header">Change Permissions <button class="modal-close" onclick="closeChmod()">&times;</button></div>
        <div class="modal-body">
            <div class="form-group">
                <label>Permission value (e.g. 755, 644)</label>
                <input type="text" id="chmodValue" value="755" maxlength="3" pattern="[0-7]{3}">
            </div>
            <label class="checkbox-wrap" style="margin-top:8px;">
                <input type="checkbox" id="chmodRecursive">
                <span>Apply recursively to folders</span>
            </label>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeChmod()">Cancel</button>
            <button class="btn btn-primary" id="chmodConfirm">Apply</button>
        </div>
    </div>
</div>

<!-- Compress Modal -->
<div class="modal-overlay" id="compressModal">
    <div class="modal">
        <div class="modal-header">Compress to ZIP <button class="modal-close" onclick="closeCompress()">&times;</button></div>
        <div class="modal-body">
            <div class="form-group">
                <label>Archive Name</label>
                <input type="text" id="compressName" value="archive.zip" placeholder="archive.zip">
            </div>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" onclick="closeCompress()">Cancel</button>
            <button class="btn btn-primary" id="compressConfirm">Compress</button>
        </div>
    </div>
</div>

<!-- Upload Progress Overlay -->
<div class="progress-overlay" id="progressOverlay">
    <div class="progress-card">
        <div class="progress-title">Uploading files...</div>
        <div class="progress-current" id="progressCurrent">Preparing...</div>
        <div class="progress-bar-wrap">
            <div class="progress-bar-bg">
                <div class="progress-bar-fill" id="progressBarFill"></div>
            </div>
            <div class="progress-percent" id="progressPercent">0%</div>
        </div>
        <div class="progress-meta">
            <span id="progressCount">0 / 0 files</span>
            <span id="progressSpeed">--</span>
        </div>
        <button class="btn btn-secondary" id="progressCancel" style="margin-top:12px; width:100%;">Cancel</button>
    </div>
</div>

<!-- Conflict Modal -->
<div class="modal-overlay" id="conflictModal">
    <div class="modal">
        <div class="modal-header">File Already Exists <button class="modal-close" onclick="closeConflict()">&times;</button></div>
        <div class="modal-body">
            <p id="conflictText">A file with this name already exists.</p>
            <label class="checkbox-wrap" style="margin-top:12px;">
                <input type="checkbox" id="conflictApplyAll">
                <span>Apply to all remaining files</span>
            </label>
        </div>
        <div class="modal-footer">
            <button class="btn btn-secondary" id="conflictCancel">Cancel</button>
            <button class="btn btn-primary" id="conflictReplace">Replace</button>
        </div>
    </div>
</div>

<!-- Upload Method Modal -->
<div class="modal-overlay" id="uploadMethodModal">
    <div class="modal">
        <div class="modal-header">Upload Method <button class="modal-close" onclick="closeUploadMethod()">&times;</button></div>
        <div class="modal-body">
            <p style="margin-bottom:12px;">You are uploading <strong id="uploadMethodCount">0</strong> item(s).<br><span id="uploadMethodFolderHint" style="color:var(--text-muted);font-size:13px;"></span></p>
            <div style="display:flex;flex-direction:column;gap:10px;">
                <button class="btn btn-primary" id="methodCompress" style="justify-content:flex-start;text-align:left;padding:16px;">
                    <span style="font-size:20px;margin-right:8px;">&#128230;</span>
                    <div>
                        <div style="font-weight:600;">Compress & Upload as ZIP</div>
                        <div style="font-size:12px;color:var(--text-muted);">Recommended. Faster for folders & many files.</div>
                    </div>
                </button>
                <button class="btn btn-secondary" id="methodDirect" style="justify-content:flex-start;text-align:left;padding:16px;">
                    <span style="font-size:20px;margin-right:8px;">&#11014;</span>
                    <div>
                        <div style="font-weight:600;">Direct Upload</div>
                        <div style="font-size:12px;color:var(--text-muted);">Upload each file individually.</div>
                    </div>
                </button>
            </div>
        </div>
    </div>
</div>

<script>window.NCM_BASE_DIR = <?php echo json_encode($config['base_dir'] ?? '/'); ?>;</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="app/assets/js/app.js?v=<?php echo time(); ?>"></script>
<?php endif; ?>
</body>
</html>
