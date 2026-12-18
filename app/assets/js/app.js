const API = 'app/api.php';
let currentPath = '/';
let selectedItems = [];
let sortCol = 'name';
let sortAsc = true;
let pendingFiles = [];
let showHidden = localStorage.getItem('ncm_showHidden') === '1';
let listAbort = null;
let busy = false;
let isMouseDown = false;
let dragStartRow = null;
let didDrag = false;
let clipboard = null; // { action: 'copy'|'move', items: [] }

function setBusy(on) {
    busy = on;
    const ov = $('#busyOverlay');
    if (ov) ov.style.display = on ? 'flex' : 'none';
}

function $(sel) { return document.querySelector(sel); }
function $$(sel) { return document.querySelectorAll(sel); }

async function api(action, params = {}, method = 'GET', signal = null) {
    const url = new URL(API, window.location.href);
    url.searchParams.set('action', action);
    if (method === 'GET') {
        for (const [k, v] of Object.entries(params)) {
            url.searchParams.set(k, v);
        }
        url.searchParams.set('_t', Date.now()); // cache-bust GET requests
    }
    const options = { method };
    if (signal) options.signal = signal;
    let body = null;
    if (method === 'POST') {
        if (params instanceof FormData) {
            body = params;
        } else {
            body = new URLSearchParams(params);
        }
    }
    if (body) options.body = body;
    const res = await fetch(url.toString(), options);
    const data = await res.json();
    if (!data.success) {
        throw new Error(data.error || 'Request failed');
    }
    return data;
}

function escapeHtml(text) {
    const div = document.createElement('div');
    div.textContent = text;
    return div.innerHTML;
}

function formatSize(bytes) {
    if (bytes === 0) return '0 B';
    const k = 1024;
    const sizes = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.floor(Math.log(bytes) / Math.log(k));
    return parseFloat((bytes / Math.pow(k, i)).toFixed(2)) + ' ' + sizes[i];
}

const transferLog = [];
let transferIdCounter = 0;

function addTransferLog(action, target, status, msg) {
    const id = ++transferIdCounter;
    const time = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    transferLog.unshift({ id, time, action, target, status, msg });
    if (transferLog.length > 200) transferLog.pop();
    renderTransferLog();
    return id;
}

function updateTransferLog(id, status, msg) {
    const entry = transferLog.find(e => e.id === id);
    if (entry) { entry.status = status; entry.msg = msg || entry.msg; renderTransferLog(); }
}

function renderTransferLog() {
    const list = $('#transferList');
    if (!list) return;
    const icons = { upload: '\u2191', download: '\u2193', delete: '\u2715', copy: '\u2398', move: '\u27a1', chmod: '\u26a1', rename: '\u270e', mkdir: '\u2611', list: '\u2630', test: '\u2713' };
    list.innerHTML = transferLog.map(e => {
        const icon = icons[e.action] || '\u25cf';
        const cls = e.status;
        return '<div class="tp-item ' + cls + '"><span class="tp-icon">' + icon + '</span><div class="tp-body"><span class="tp-action">' + escapeHtml(e.action) + '</span><span class="tp-target">' + escapeHtml(e.target) + '</span>' + (e.msg ? '<span class="tp-msg">' + escapeHtml(e.msg) + '</span>' : '') + '<span class="tp-time">' + e.time + '</span></div></div>';
    }).join('');
}

function clearTransferLog() {
    transferLog.length = 0;
    renderTransferLog();
}

function isTextFile(name) {
    const ext = name.split('.').pop().toLowerCase();
    const textExts = ['txt','php','html','htm','css','js','json','xml','md','sql','ini','log','yaml','yml','twig','tpl','env','config'];
    return textExts.includes(ext) || name === '.htaccess';
}

function updateStatus(msg) {
    $('#statusText').textContent = msg;
}

async function loadDir(path) {
    if (busy) return;
    if (listAbort) { listAbort.abort(); }
    listAbort = new AbortController();
    setBusy(true);
    currentPath = path;
    updateStatus('Loading...');
    const logId = addTransferLog('list', path, 'pending');
    try {
        const data = await api('list', { path }, 'GET', listAbort.signal);
        renderBreadcrumb(data.path);
        renderItems(data.items);
        clearSelection();
        updateStatus(data.items.length + ' items');
        updateTransferLog(logId, 'success', data.items.length + ' items');
    } catch (e) {
        if (e.name === 'AbortError') {
            updateTransferLog(logId, 'error', 'Cancelled');
            return;
        }
        updateStatus('Error: ' + e.message);
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        listAbort = null;
        setBusy(false);
    }
}

function renderBreadcrumb(path) {
    const baseDir = (window.NCM_BASE_DIR || '/').replace(/\/$/, '');
    const baseParts = baseDir.split('/').filter(Boolean);
    const relParts = path.split('/').filter(Boolean);
    let html = '<span data-path="/">🏠 Root</span>';
    let acc = '';
    baseParts.forEach(part => {
        acc += '/' + part;
        html += '<span class="sep">/</span><span class="base-part" data-path="/">' + escapeHtml(part) + '</span>';
    });
    relParts.forEach(part => {
        acc += '/' + part;
        html += '<span class="sep">/</span><span data-path="' + acc.replace(baseDir, '') + '">' + escapeHtml(part) + '</span>';
    });
    $('#breadcrumb').innerHTML = html;
    $$('#breadcrumb span[data-path]').forEach(el => {
        el.addEventListener('click', () => { if (!busy) loadDir(el.dataset.path); });
    });
}

function renderItems(items) {
    const tbody = $('#fileTable tbody');
    tbody.innerHTML = '';
    
    items = items.filter(item => {
        if (item.name === '.' || item.name === '..') return false;
        if (!showHidden && item.name.charAt(0) === '.') return false;
        return true;
    });
    
    items.sort((a, b) => {
        if (a.is_dir !== b.is_dir) return a.is_dir ? -1 : 1;
        let cmp = 0;
        if (sortCol === 'size') cmp = a.size - b.size;
        else if (sortCol === 'date') cmp = a.date.localeCompare(b.date);
        else cmp = a.name.localeCompare(b.name);
        return sortAsc ? cmp : -cmp;
    });
    
    items.forEach(item => {
        const tr = document.createElement('tr');
        tr.dataset.name = item.name;
        tr.dataset.isDir = item.is_dir ? '1' : '0';
        tr.dataset.path = (currentPath.replace(/\/$/, '') + '/' + item.name);
        const icon = item.is_dir ? '\ud83d\udcc1' : '\ud83d\udcc4';
        const isSel = selectedItems.some(s => s.path === tr.dataset.path);
        if (isSel) tr.classList.add('selected');
        tr.innerHTML = '<td style="width:32px;"><input type="checkbox" class="row-chk" data-path="' + tr.dataset.path + '"' + (isSel ? ' checked' : '') + '></td><td>' + icon + ' ' + escapeHtml(item.name) + '</td><td class="meta">' + (item.is_dir ? 'Folder' : formatSize(item.size)) + '</td><td class="meta">' + escapeHtml(item.date) + '</td><td class="meta">' + escapeHtml(item.perms) + '</td>';
        const chk = tr.querySelector('.row-chk');
        chk.addEventListener('change', (e) => {
            e.stopPropagation();
            toggleSelect(tr.dataset.path, item.name, item.is_dir, chk.checked);
        });
        tr.addEventListener('mousedown', (e) => {
            if (busy) return;
            if (e.target.classList.contains('row-chk')) return;
            isMouseDown = true;
            didDrag = false;
            dragStartRow = tr;
        });
        tr.addEventListener('mouseover', (e) => {
            if (!isMouseDown) return;
            if (e.target.classList.contains('row-chk')) return;
            didDrag = true;
            selectRange(dragStartRow, tr);
        });
        tr.addEventListener('click', (e) => {
            if (busy) return;
            if (e.target.classList.contains('row-chk')) return;
            if (didDrag) return;
            e.stopPropagation();
            if (item.is_dir) {
                loadDir(tr.dataset.path);
                return;
            }
            $$('#fileTable tbody tr').forEach(r => r.classList.remove('selected'));
            $$('.row-chk').forEach(c => c.checked = false);
            tr.classList.add('selected');
            chk.checked = true;
            selectedItems = [{ name: item.name, isDir: false, path: tr.dataset.path }];
            updateToolbar();
        });
        tr.addEventListener('dblclick', () => {
            if (item.is_dir) {
                loadDir(tr.dataset.path);
            } else if (isTextFile(item.name)) {
                openEdit(tr.dataset.path, item.name);
            } else {
                downloadFile(tr.dataset.path);
            }
        });
        tbody.appendChild(tr);
    });
}

function toggleSelect(path, name, isDir, checked) {
    if (checked) {
        if (!selectedItems.some(s => s.path === path)) {
            selectedItems.push({ name, isDir, path });
        }
    } else {
        selectedItems = selectedItems.filter(s => s.path !== path);
    }
    $$('#fileTable tbody tr').forEach(r => {
        const has = selectedItems.some(s => s.path === r.dataset.path);
        r.classList.toggle('selected', has);
    });
    updateToolbar();
}

function updateToolbar() {
    const hasSel = selectedItems.length > 0;
    const singleSel = selectedItems.length === 1;
    const firstIsDir = singleSel ? selectedItems[0].isDir : false;
    const firstName = singleSel ? selectedItems[0].name : '';

    $('#btnBulkDelete').disabled = !hasSel;
    $('#btnBulkCopy').disabled = !hasSel;
    $('#btnBulkMove').disabled = !hasSel;
    $('#btnBulkChmod').disabled = !hasSel;
    $('#btnSelectAll').style.display = hasSel ? 'none' : 'inline-flex';
    $('#btnClearSel').style.display = hasSel ? 'inline-flex' : 'none';
    $('#selInfo').textContent = hasSel ? (selectedItems.length + (selectedItems.length === 1 ? ' selected' : ' selected')) : '';
    $('#selInfo').style.display = hasSel ? 'inline-block' : 'none';
    $('#selInfoSep').style.display = hasSel ? 'inline-block' : 'none';

    $('#btnDelete').disabled = !hasSel;
    $('#btnRename').disabled = !singleSel;
    $('#btnEdit').disabled = !singleSel || firstIsDir || !isTextFile(firstName);
    $('#btnDownload').disabled = !singleSel || firstIsDir;
    $('#btnCompress').disabled = !hasSel;
    const singleZip = singleSel && !firstIsDir && firstName.toLowerCase().endsWith('.zip');
    $('#btnExtract').disabled = !singleZip;
}

function downloadFile(path) {
    addTransferLog('download', path, 'success');
    const url = API + '?action=download&path=' + encodeURIComponent(path);
    const a = document.createElement('a');
    a.href = url;
    a.download = '';
    document.body.appendChild(a);
    a.click();
    a.remove();
}

function clearSelection() {
    selectedItems = [];
    $$('#fileTable tbody tr').forEach(r => r.classList.remove('selected'));
    $$('.row-chk').forEach(c => c.checked = false);
    $('#chkSelectAll').checked = false;
    updateToolbar();
}

function selectAllVisible() {
    const allRows = $$('#fileTable tbody tr');
    selectedItems = [];
    allRows.forEach(r => {
        r.classList.add('selected');
        const chk = r.querySelector('.row-chk');
        if (chk) chk.checked = true;
        selectedItems.push({ name: r.dataset.name, isDir: r.dataset.isDir === '1', path: r.dataset.path });
    });
    $('#chkSelectAll').checked = true;
    updateToolbar();
}

function selectRange(startTr, endTr) {
    const rows = Array.from($$('#fileTable tbody tr'));
    const startIdx = rows.indexOf(startTr);
    const endIdx = rows.indexOf(endTr);
    if (startIdx === -1 || endIdx === -1) return;
    const min = Math.min(startIdx, endIdx);
    const max = Math.max(startIdx, endIdx);
    selectedItems = [];
    rows.forEach((r, i) => {
        if (i >= min && i <= max) {
            r.classList.add('selected');
            const chk = r.querySelector('.row-chk');
            if (chk) chk.checked = true;
            selectedItems.push({ name: r.dataset.name, isDir: r.dataset.isDir === '1', path: r.dataset.path });
        } else {
            r.classList.remove('selected');
            const chk = r.querySelector('.row-chk');
            if (chk) chk.checked = false;
        }
    });
    updateToolbar();
}

/* Bulk actions */
async function doBulkDelete() {
    if (busy) return;
    if (!selectedItems.length) return;
    const count = selectedItems.length;
    const msg = 'Delete ' + count + ' selected item' + (count > 1 ? 's' : '') + '?' + (selectedItems.some(s => s.isDir) ? ' All folder contents will be removed.' : '');
    if (!confirm(msg)) return;
    setBusy(true);
    updateStatus('Deleting...');
    for (const item of selectedItems) {
        const logId = addTransferLog('delete', item.name, 'pending');
        try {
            await api('delete', { path: item.path, is_dir: item.isDir ? '1' : '0' });
            updateTransferLog(logId, 'success');
        } catch (e) {
            updateTransferLog(logId, 'error', e.message);
            alert('Failed to delete "' + item.name + '": ' + e.message);
        }
    }
    clearSelection();
    await loadDir(currentPath);
    setBusy(false);
}

let destAction = ''; // 'copy' or 'move'

function openDestModal(action) {
    destAction = action;
    $('#destTitle').textContent = action === 'copy' ? 'Copy to' : 'Move to';
    $('#destPath').value = currentPath;
    $('#destModal').classList.add('active');
}

function closeDest() {
    $('#destModal').classList.remove('active');
}

async function doDestConfirm() {
    if (busy) return;
    const dest = $('#destPath').value.trim();
    if (!dest) return;
    closeDest();
    setBusy(true);
    updateStatus(destAction === 'copy' ? 'Copying...' : 'Moving...');
    for (const item of selectedItems) {
        const logId = addTransferLog(destAction, item.name + ' \u2192 ' + dest, 'pending');
        try {
            await api(destAction, { src: item.path, dest: dest });
            updateTransferLog(logId, 'success');
        } catch (e) {
            updateTransferLog(logId, 'error', e.message);
            alert('Failed to ' + destAction + ' "' + item.name + '": ' + e.message);
        }
    }
    clearSelection();
    await loadDir(currentPath);
    setBusy(false);
}

function openChmodModal() {
    $('#chmodModal').classList.add('active');
    $('#chmodValue').focus();
}

function closeChmod() {
    $('#chmodModal').classList.remove('active');
}

async function doChmod() {
    if (busy) return;
    const val = $('#chmodValue').value.trim();
    const recursive = $('#chmodRecursive').checked;
    if (!/^[0-7]{3}$/.test(val)) {
        alert('Please enter a valid 3-digit octal permission (e.g. 755, 644).');
        return;
    }
    closeChmod();
    setBusy(true);
    updateStatus('Changing permissions...');
    for (const item of selectedItems) {
        const logId = addTransferLog('chmod', item.name + ' (' + val + ')', 'pending');
        try {
            await api('chmod', { path: item.path, value: val, recursive: recursive ? '1' : '0' });
            updateTransferLog(logId, 'success');
        } catch (e) {
            updateTransferLog(logId, 'error', e.message);
            alert('Failed on "' + item.name + '": ' + e.message);
        }
    }
    clearSelection();
    await loadDir(currentPath);
    setBusy(false);
}

async function doPasteClipboard() {
    if (!clipboard || !clipboard.items.length) return;
    if (busy) return;
    setBusy(true);
    const action = clipboard.action;
    updateStatus(action === 'copy' ? 'Pasting (copy)...' : 'Pasting (move)...');
    for (const item of clipboard.items) {
        const logId = addTransferLog(action, item.name + ' \u2192 ' + currentPath, 'pending');
        try {
            await api(action, { src: item.path, dest: currentPath });
            updateTransferLog(logId, 'success');
        } catch (e) {
            updateTransferLog(logId, 'error', e.message);
            alert('Failed to ' + action + ' "' + item.name + '": ' + e.message);
        }
    }
    if (clipboard.action === 'move') clipboard = null;
    await loadDir(currentPath);
    setBusy(false);
}

/* Upload */
let uploadConflictChoice = null; // 'replace' | 'cancel' | null
let uploadResolve = null;
let uploadCancelled = false;
let currentXhr = null;

function openUpload() {
    $('#uploadModal').classList.add('active');
    $('#uploadFiles').value = '';
    pendingFiles = [];
    $('#uploadList').innerHTML = '';
}

function closeUpload() {
    $('#uploadModal').classList.remove('active');
}

function openConflict(name) {
    $('#conflictText').textContent = 'A file named "' + name + '" already exists in this folder.';
    $('#conflictApplyAll').checked = false;
    $('#conflictModal').classList.add('active');
}

function closeConflict() {
    $('#conflictModal').classList.remove('active');
}

function onConflictChoice(choice) {
    const applyAll = $('#conflictApplyAll').checked;
    closeConflict();
    if (applyAll) {
        uploadConflictChoice = choice;
    }
    if (uploadResolve) uploadResolve(choice);
}

function showProgress() {
    uploadCancelled = false;
    $('#progressOverlay').classList.add('active');
    $('#progressBarFill').style.width = '0%';
    $('#progressPercent').textContent = '0%';
    $('#progressCurrent').textContent = 'Preparing...';
    $('#progressCount').textContent = '0 / 0 files';
    $('#progressSpeed').textContent = '--';
}

function hideProgress() {
    $('#progressOverlay').classList.remove('active');
    currentXhr = null;
}

function updateProgressUI(currentFile, currentIndex, totalFiles, loaded, total, startTime) {
    $('#progressCurrent').textContent = currentFile;
    $('#progressCount').textContent = (currentIndex) + ' / ' + totalFiles + ' files';

    let pct = 0;
    if (total > 0) {
        pct = Math.round((loaded / total) * 100);
    }
    $('#progressBarFill').style.width = pct + '%';
    $('#progressPercent').textContent = pct + '%';

    const elapsed = (Date.now() - startTime) / 1000;
    if (elapsed > 0 && loaded > 0) {
        const speed = loaded / elapsed;
        $('#progressSpeed').textContent = formatSize(Math.round(speed)) + '/s';
    }
}

function uploadFileWithProgress(file, relPath, onProgress) {
    return new Promise((resolve, reject) => {
        if (uploadCancelled) { reject(new Error('Cancelled')); return; }
        const xhr = new XMLHttpRequest();
        currentXhr = xhr;
        const form = new FormData();
        form.append('action', 'upload');
        form.append('path', currentPath);
        form.append('relative_path', relPath);
        form.append('file', file);
        xhr.open('POST', API);
        xhr.upload.addEventListener('progress', (e) => {
            if (e.lengthComputable && onProgress) {
                onProgress(e.loaded, e.total);
            }
        });
        xhr.addEventListener('load', () => {
            currentXhr = null;
            if (xhr.status >= 200 && xhr.status < 300) {
                try {
                    const data = JSON.parse(xhr.responseText);
                    if (data.success) resolve(data);
                    else reject(new Error(data.error || 'Upload failed'));
                } catch {
                    reject(new Error('Invalid server response'));
                }
            } else {
                reject(new Error('HTTP ' + xhr.status));
            }
        });
        xhr.addEventListener('error', () => { currentXhr = null; reject(new Error('Network error')); });
        xhr.addEventListener('abort', () => { currentXhr = null; reject(new Error('Cancelled')); });
        xhr.send(form);
    });
}

function cancelUpload() {
    uploadCancelled = true;
    if (currentXhr) { currentXhr.abort(); }
    hideProgress();
}

/* Folder traversal helpers */
function getFileFromEntry(entry) {
    return new Promise((resolve, reject) => {
        entry.file(resolve, reject);
    });
}

async function scanDirectory(entry, path) {
    const results = [];
    const reader = entry.createReader();
    // readEntries() returns entries in batches; keep reading until empty
    while (true) {
        const entries = await new Promise((resolve, reject) => {
            reader.readEntries(resolve, reject);
        });
        if (!entries || entries.length === 0) break;
        for (const e of entries) {
            if (e.isDirectory) {
                results.push(...await scanDirectory(e, path + e.name + '/'));
            } else {
                const file = await getFileFromEntry(e);
                results.push({ file, relPath: path + e.name });
            }
        }
    }
    return results;
}

async function scanDroppedItems(dataTransferItems) {
    const results = [];
    for (const item of dataTransferItems) {
        const entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null;
        if (!entry) {
            const file = item.getAsFile();
            if (file) results.push({ file, relPath: file.name });
            continue;
        }
        if (entry.isDirectory) {
            results.push(...await scanDirectory(entry, ''));
        } else {
            const file = await getFileFromEntry(entry);
            results.push({ file, relPath: file.name });
        }
    }
    return results;
}

/* Upload method choice */
let pendingUploadFiles = [];
let uploadMethodResolve = null;

function shouldShowUploadMethod(files) {
    return files.length > 1 || files.some(f => f.relPath && f.relPath.includes('/'));
}

function openUploadMethod(files) {
    pendingUploadFiles = files;
    $('#uploadMethodCount').textContent = files.length;
    const hasFolder = files.some(f => f.relPath && f.relPath.includes('/'));
    $('#uploadMethodFolderHint').textContent = hasFolder ? 'Contains folders. Compressing is strongly recommended.' : '';
    $('#uploadMethodModal').classList.add('active');
}

function closeUploadMethod() {
    if (uploadMethodResolve) {
        uploadMethodResolve('cancel');
        uploadMethodResolve = null;
    }
    $('#uploadMethodModal').classList.remove('active');
}

function onUploadMethodChoice(method) {
    $('#uploadMethodModal').classList.remove('active');
    if (uploadMethodResolve) {
        uploadMethodResolve(method);
        uploadMethodResolve = null;
    }
}

async function compressAndUpload(files) {
    uploadConflictChoice = null;
    showProgress();
    const fileCount = files.length;
    const logId = addTransferLog('upload', 'Compressing ' + fileCount + ' files locally...', 'pending');

    let zipBlob;
    try {
        if (typeof JSZip === 'undefined') {
            throw new Error('JSZip library not loaded. Check your internet connection.');
        }

        const zip = new JSZip();
        for (let i = 0; i < files.length; i++) {
            const f = files[i];
            $('#progressCurrent').textContent = 'Adding ' + (i + 1) + ' / ' + fileCount + ' files to zip...';
            $('#progressCount').textContent = f.relPath;
            const buf = f.data || await f.file.arrayBuffer();
            zip.file(f.relPath, buf);
        }

        $('#progressCurrent').textContent = 'Generating zip archive...';
        $('#progressCount').textContent = fileCount + ' files';
        zipBlob = await zip.generateAsync({ type: 'blob', compression: 'DEFLATE', compressionOptions: { level: 6 } });
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert('Local compression failed: ' + e.message);
        hideProgress();
        setBusy(false);
        return;
    }

    updateTransferLog(logId, 'success', 'Archive ready (' + formatSize(zipBlob.size) + ')');

    // Upload the zip to remote server
    const zipName = 'archive.zip';
    let existingNames = new Set();
    try {
        const dirData = await api('list', { path: currentPath });
        dirData.items.forEach(item => existingNames.add(item.name));
    } catch (e) {}

    if (existingNames.has(zipName)) {
        openConflict(zipName);
        const choice = await new Promise(resolve => { uploadResolve = resolve; });
        if (choice === 'cancel') {
            addTransferLog('upload', zipName, 'error', 'Skipped (cancelled)');
            hideProgress();
            uploadConflictChoice = null;
            return;
        }
    }

    const zipFile = new File([zipBlob], zipName, { type: 'application/zip' });
    const uploadLogId = addTransferLog('upload', 'Uploading ' + zipName + ' to server', 'pending');
    try {
        await uploadFileWithProgress(zipFile, zipName, (loaded, total) => {
            updateProgressUI('Uploading ' + zipName + ' to server', 1, 1, loaded, total, Date.now());
        });
        updateTransferLog(uploadLogId, 'success');
    } catch (e) {
        updateTransferLog(uploadLogId, 'error', e.message);
        alert('Failed to upload archive: ' + e.message);
    }
    uploadConflictChoice = null;
    hideProgress();
}

/* Process upload queue: files is array of {file, relPath} */
async function processUploadQueue(files, listEl) {
    uploadConflictChoice = null;
    const totalFiles = files.length;
    const startTime = Date.now();
    let completedFiles = 0;
    showProgress();

    // Step 1: Fetch directory listing once for conflict check at top level
    let existingNames = new Set();
    try {
        const dirData = await api('list', { path: currentPath });
        dirData.items.forEach(item => existingNames.add(item.name));
    } catch (e) {
        // proceed anyway
    }

    // Step 2: Build top-level item map for conflict detection
    const topLevelNames = new Set();
    files.forEach(f => {
        const top = f.relPath.split('/')[0];
        if (top) topLevelNames.add(top);
    });

    let conflictResolved = false;
    for (const topName of topLevelNames) {
        if (!existingNames.has(topName)) continue;
        if (uploadConflictChoice === 'replace') break;
        if (uploadConflictChoice === 'cancel') break;
        openConflict(topName);
        const choice = await new Promise(resolve => { uploadResolve = resolve; });
        if (choice === 'cancel') {
            uploadConflictChoice = 'cancel';
            break;
        }
        conflictResolved = true;
    }

    if (uploadConflictChoice === 'cancel') {
        for (const f of files) {
            addTransferLog('upload', f.relPath, 'error', 'Skipped (cancelled)');
        }
        hideProgress();
        return;
    }

    // Step 3: Upload each file
    for (const f of files) {
        if (uploadCancelled) break;

        const div = document.createElement('div');
        div.textContent = 'Uploading ' + f.relPath + '...';
        div.style.padding = '4px 0';
        if (listEl) listEl.appendChild(div);

        const logId = addTransferLog('upload', f.relPath, 'pending');
        try {
            // Use pre-read data for drag-and-drop, or File object for file input
            const uploadBlob = f.data ? new Blob([f.data], { type: f.file.type || 'application/octet-stream' }) : f.file;
            await uploadFileWithProgress(uploadBlob, f.relPath, (loaded, total) => {
                updateProgressUI(f.relPath, completedFiles + 1, totalFiles, loaded, total, startTime);
            });
            completedFiles++;
            if (listEl) { div.textContent = '\u2705 ' + f.relPath; div.style.color = 'var(--success)'; }
            updateTransferLog(logId, 'success');
        } catch (e) {
            if (listEl) { div.textContent = '\u274c ' + f.relPath + ': ' + e.message; div.style.color = 'var(--danger)'; }
            updateTransferLog(logId, 'error', e.message);
        }
    }

    uploadConflictChoice = null;
    hideProgress();
}

async function doUpload() {
    if (busy) return;
    if (pendingFiles.length === 0) return;
    const list = $('#uploadList');
    list.innerHTML = '';

    // Read file data to memory before async modal — ensures consistency with drag-and-drop
    const hasData = pendingFiles.some(f => f.data);
    if (!hasData && pendingFiles.length > 0) {
        showProgress();
        $('#progressCurrent').textContent = 'Reading ' + pendingFiles.length + ' files...';
        $('#progressCount').textContent = 'Please wait';
        try {
            for (let i = 0; i < pendingFiles.length; i++) {
                $('#progressCurrent').textContent = 'Reading ' + (i + 1) + ' / ' + pendingFiles.length;
                if (!pendingFiles[i].data) {
                    pendingFiles[i].data = await readFileData(pendingFiles[i].file);
                }
            }
        } catch (e) {
            alert('Failed to read files: ' + e.message);
            hideProgress();
            return;
        }
        hideProgress();
    }

    setBusy(true);
    closeUpload();
    if (shouldShowUploadMethod(pendingFiles)) {
        openUploadMethod(pendingFiles);
        const choice = await new Promise(resolve => { uploadMethodResolve = resolve; });
        if (choice === 'compress') {
            await compressAndUpload(pendingFiles);
        } else if (choice === 'direct') {
            await processUploadQueue(pendingFiles, list);
        }
        // if choice is 'cancel' or null, do nothing
    } else {
        await processUploadQueue(pendingFiles, list);
    }
    pendingFiles = [];
    setBusy(false);
    await loadDir(currentPath);
}

async function readFileData(file) {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result);
        reader.onerror = () => reject(new Error('Failed to read file: ' + file.name));
        reader.readAsArrayBuffer(file);
    });
}

async function handleDroppedFiles(dataTransfer) {
    if (busy) return;
    let items = [];

    // Try File System API first — properly handles directories
    if (dataTransfer.items && dataTransfer.items.length) {
        items = await scanDroppedItems(Array.from(dataTransfer.items));
    }

    // Fallback: use dataTransfer.files, but only actual files (skip directories)
    if (items.length === 0 && dataTransfer.files && dataTransfer.files.length) {
        for (const f of Array.from(dataTransfer.files)) {
            if (f.size === 0 && !f.type) continue; // likely a directory
            items.push({ file: f, relPath: f.webkitRelativePath || f.name });
        }
    }

    if (items.length === 0) return;

    // Read all file data immediately before showing modal — dragged File objects become invalid after drop event
    $('#progressCurrent').textContent = 'Reading ' + items.length + ' files...';
    $('#progressCount').textContent = 'Please wait';
    showProgress();
    try {
        for (let i = 0; i < items.length; i++) {
            $('#progressCurrent').textContent = 'Reading ' + (i + 1) + ' / ' + items.length;
            items[i].data = await readFileData(items[i].file);
        }
    } catch (e) {
        alert('Failed to read dropped files: ' + e.message);
        hideProgress();
        return;
    }
    hideProgress();

    setBusy(true);
    if (shouldShowUploadMethod(items)) {
        openUploadMethod(items);
        const choice = await new Promise(resolve => { uploadMethodResolve = resolve; });
        if (choice === 'compress') {
            await compressAndUpload(items);
        } else if (choice === 'direct') {
            await processUploadQueue(items, null);
        }
        // if choice is 'cancel' or null, do nothing
    } else {
        await processUploadQueue(items, null);
    }
    setBusy(false);
    await loadDir(currentPath);
}

/* New Folder */
function openMkdir() {
    $('#mkdirModal').classList.add('active');
    $('#mkdirName').value = '';
    $('#mkdirName').focus();
}

function closeMkdir() {
    $('#mkdirModal').classList.remove('active');
}

async function doMkdir() {
    if (busy) return;
    const name = $('#mkdirName').value.trim();
    if (!name) return;
    setBusy(true);
    const logId = addTransferLog('mkdir', name, 'pending');
    try {
        await api('mkdir', { path: currentPath, name });
        closeMkdir();
        updateTransferLog(logId, 'success');
        await loadDir(currentPath);
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        setBusy(false);
    }
}

/* Delete */
async function doDelete() {
    if (busy) return;
    if (!selectedItems.length) return;
    if (selectedItems.length > 1) {
        return doBulkDelete();
    }
    const first = selectedItems[0];
    const msg = 'Delete "' + first.name + '"?' + (first.isDir ? ' All contents will be removed.' : '');
    if (!confirm(msg)) return;
    setBusy(true);
    const logId = addTransferLog('delete', first.name, 'pending');
    try {
        await api('delete', { path: first.path, is_dir: first.isDir ? '1' : '0' });
        updateTransferLog(logId, 'success');
        clearSelection();
        await loadDir(currentPath);
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        setBusy(false);
    }
}

/* Rename */
function openRename() {
    if (!selectedItems.length) return;
    const first = selectedItems[0];
    $('#renameModal').classList.add('active');
    $('#renameOld').value = first.name;
    $('#renameNew').value = first.name;
    $('#renameNew').focus();
    $('#renameNew').select();
}

function closeRename() {
    $('#renameModal').classList.remove('active');
}

async function doRename() {
    if (busy) return;
    if (!selectedItems.length) return;
    const first = selectedItems[0];
    const newName = $('#renameNew').value.trim();
    if (!newName || newName === first.name) {
        closeRename();
        return;
    }
    const dir = first.path.substring(0, first.path.lastIndexOf('/'));
    const newPath = (dir || '') + '/' + newName;
    setBusy(true);
    const logId = addTransferLog('rename', first.name + ' \u2192 ' + newName, 'pending');
    try {
        await api('rename', { old: first.path, new: newPath });
        updateTransferLog(logId, 'success');
        closeRename();
        clearSelection();
        await loadDir(currentPath);
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        setBusy(false);
    }
}

/* Edit */
async function openEdit(path, name) {
    $('#editTitle').textContent = 'Edit: ' + name;
    $('#editPath').value = path;
    $('#editContent').value = 'Loading...';
    $('#editModal').classList.add('active');
    const logId = addTransferLog('read', name, 'pending');
    try {
        const data = await api('read', { path });
        $('#editContent').value = data.content;
        updateTransferLog(logId, 'success');
    } catch (e) {
        $('#editContent').value = 'Error: ' + e.message;
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    }
}

function closeEdit() {
    $('#editModal').classList.remove('active');
}

async function doSaveEdit() {
    if (busy) return;
    const path = $('#editPath').value;
    const content = $('#editContent').value;
    const btn = $('#editSave');
    const originalHTML = btn.innerHTML;
    setBusy(true);
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>Saving...';
    const logId = addTransferLog('write', path, 'pending');
    try {
        await api('write', { path, content }, 'POST');
        updateTransferLog(logId, 'success');
        closeEdit();
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = originalHTML;
        setBusy(false);
    }
}

/* Compress / Extract */
function openCompress() {
    if (!selectedItems.length) return;
    $('#compressModal').classList.add('active');
    $('#compressName').value = 'archive.zip';
    $('#compressName').focus();
}
function closeCompress() {
    $('#compressModal').classList.remove('active');
}
async function doCompress() {
    if (busy) return;
    const name = $('#compressName').value.trim();
    if (!name) return;
    const items = selectedItems.map(s => s.name);
    const btn = $('#compressConfirm');
    const originalHTML = btn.innerHTML;
    setBusy(true);
    btn.disabled = true;
    btn.innerHTML = '<span class="spinner"></span>Compressing...';
    const logId = addTransferLog('compress', name, 'pending');
    try {
        await api('compress', { path: currentPath, items: JSON.stringify(items), name }, 'POST');
        updateTransferLog(logId, 'success');
        closeCompress();
        clearSelection();
        await loadDir(currentPath);
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        btn.disabled = false;
        btn.innerHTML = originalHTML;
        setBusy(false);
    }
}
async function doExtract() {
    if (busy) return;
    if (!selectedItems.length) return;
    const item = selectedItems[0];
    if (!item.name.toLowerCase().endsWith('.zip')) return;
    if (!confirm('Extract "' + item.name + '" to current folder?')) return;
    setBusy(true);
    const logId = addTransferLog('extract', item.name, 'pending');
    try {
        await api('extract', { path: item.path, dest: currentPath }, 'POST');
        updateTransferLog(logId, 'success');
        clearSelection();
        await loadDir(currentPath);
    } catch (e) {
        updateTransferLog(logId, 'error', e.message);
        alert(e.message);
    } finally {
        setBusy(false);
    }
}

/* Event Listeners */
document.addEventListener('mouseup', () => {
    if (isMouseDown) {
        isMouseDown = false;
        dragStartRow = null;
    }
});

document.addEventListener('DOMContentLoaded', () => {
    // Sort headers
    $$('.file-table th[data-sort]').forEach(th => {
        th.addEventListener('click', () => {
            if (busy) return;
            const col = th.dataset.sort;
            if (sortCol === col) sortAsc = !sortAsc;
            else { sortCol = col; sortAsc = true; }
            loadDir(currentPath);
        });
    });
    
    // Toolbar
    $('#btnRefresh').addEventListener('click', () => loadDir(currentPath));
    $('#btnMkdir').addEventListener('click', openMkdir);
    $('#btnUpload').addEventListener('click', openUpload);
    $('#btnDelete').addEventListener('click', doDelete);
    $('#btnRename').addEventListener('click', openRename);
    $('#btnEdit').addEventListener('click', () => { if (selectedItems.length) openEdit(selectedItems[0].path, selectedItems[0].name); });
    $('#btnDownload').addEventListener('click', () => { if (selectedItems.length) downloadFile(selectedItems[0].path); });
    $('#btnBulkDelete').addEventListener('click', doBulkDelete);
    $('#btnBulkCopy').addEventListener('click', () => openDestModal('copy'));
    $('#btnBulkMove').addEventListener('click', () => openDestModal('move'));
    $('#btnBulkChmod').addEventListener('click', openChmodModal);
    $('#btnSelectAll').addEventListener('click', selectAllVisible);
    $('#btnClearSel').addEventListener('click', clearSelection);
    $('#chkSelectAll').addEventListener('change', (e) => {
        const allRows = $$('#fileTable tbody tr');
        if (e.target.checked) {
            allRows.forEach(r => {
                r.classList.add('selected');
                const chk = r.querySelector('.row-chk');
                if (chk) chk.checked = true;
                const p = r.dataset.path;
                const n = r.dataset.name;
                const d = r.dataset.isDir === '1';
                if (!selectedItems.some(s => s.path === p)) {
                    selectedItems.push({ name: n, isDir: d, path: p });
                }
            });
        } else {
            allRows.forEach(r => {
                r.classList.remove('selected');
                const chk = r.querySelector('.row-chk');
                if (chk) chk.checked = false;
            });
            selectedItems = [];
        }
        updateToolbar();
    });
    $('#destConfirm').addEventListener('click', doDestConfirm);
    $('#chmodConfirm').addEventListener('click', doChmod);
    $('#progressCancel').addEventListener('click', cancelUpload);
    
    // Click background to deselect
    $('#fileTable').addEventListener('click', (e) => {
        if (e.target === $('#fileTable') || e.target.tagName === 'TBODY') {
            clearSelection();
        }
    });
    
    // Modals
    $('#mkdirConfirm').addEventListener('click', doMkdir);
    $('#mkdirCancel').addEventListener('click', closeMkdir);
    $('#renameConfirm').addEventListener('click', doRename);
    $('#renameCancel').addEventListener('click', closeRename);
    $('#editSave').addEventListener('click', doSaveEdit);
    $('#editCancel').addEventListener('click', closeEdit);
    $('#compressConfirm').addEventListener('click', doCompress);
    $('#uploadConfirm').addEventListener('click', doUpload);
    $('#uploadCancel').addEventListener('click', closeUpload);
    $('#btnCompress').addEventListener('click', openCompress);
    $('#btnExtract').addEventListener('click', doExtract);
    $('#uploadDrop').addEventListener('click', () => $('#uploadFiles').click());
    $('#uploadFiles').addEventListener('change', () => {
        const rawFiles = Array.from($('#uploadFiles').files);
        pendingFiles = rawFiles.map(f => ({ file: f, relPath: f.webkitRelativePath || f.name }));
        const list = $('#uploadList');
        list.innerHTML = '';
        for (const f of pendingFiles) {
            const d = document.createElement('div');
            d.textContent = f.relPath;
            list.appendChild(d);
        }
    });
    
    // Drag & drop on upload modal
    const dropZone = $('#uploadDrop');
    dropZone.addEventListener('dragover', (e) => { e.preventDefault(); dropZone.classList.add('dragover'); });
    dropZone.addEventListener('dragleave', () => dropZone.classList.remove('dragover'));
    dropZone.addEventListener('drop', async (e) => {
        e.preventDefault();
        dropZone.classList.remove('dragover');
        let items = [];
        if (e.dataTransfer.items && e.dataTransfer.items.length) {
            items = await scanDroppedItems(Array.from(e.dataTransfer.items));
        }
        if (items.length === 0 && e.dataTransfer.files && e.dataTransfer.files.length) {
            items = Array.from(e.dataTransfer.files).map(f => ({ file: f, relPath: f.webkitRelativePath || f.name }));
        }
        pendingFiles = items;
        const list = $('#uploadList');
        list.innerHTML = '';
        for (const f of pendingFiles) {
            const d = document.createElement('div');
            d.textContent = f.relPath;
            list.appendChild(d);
        }
    });
    
    // Drag & drop on main file area
    const mainArea = $('#mainArea');
    const dropOverlay = $('#dropOverlay');
    if (mainArea && dropOverlay) {
        ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(evt => {
            document.body.addEventListener(evt, (e) => e.preventDefault());
        });
        mainArea.addEventListener('dragenter', (e) => {
            e.preventDefault();
            dropOverlay.classList.add('active');
        });
        dropOverlay.addEventListener('dragover', (e) => e.preventDefault());
        dropOverlay.addEventListener('dragleave', (e) => {
            if (e.target === dropOverlay) dropOverlay.classList.remove('active');
        });
        dropOverlay.addEventListener('drop', async (e) => {
            e.preventDefault();
            dropOverlay.classList.remove('active');
            await handleDroppedFiles(e.dataTransfer);
        });
    }
    
    // Conflict modal
    $('#conflictReplace').addEventListener('click', () => onConflictChoice('replace'));
    $('#conflictCancel').addEventListener('click', () => onConflictChoice('cancel'));

    // Upload method modal
    $('#methodCompress').addEventListener('click', () => onUploadMethodChoice('compress'));
    $('#methodDirect').addEventListener('click', () => onUploadMethodChoice('direct'));

    // Close modals on outside click
    $$('.modal-overlay').forEach(ov => {
        ov.addEventListener('click', (e) => {
            if (e.target === ov) {
                if (ov.id === 'uploadMethodModal' && uploadMethodResolve) {
                    uploadMethodResolve('cancel');
                }
                ov.classList.remove('active');
            }
        });
    });

    // Keyboard shortcuts
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            const methodModal = $('#uploadMethodModal');
            if (methodModal.classList.contains('active') && uploadMethodResolve) {
                uploadMethodResolve('cancel');
            }
            $$('.modal-overlay').forEach(ov => ov.classList.remove('active'));
            return;
        }
        const tag = document.activeElement?.tagName;
        if (tag === 'INPUT' || tag === 'TEXTAREA') return;
        if (e.ctrlKey || e.metaKey) {
            if (e.key === 'a') {
                e.preventDefault();
                selectAllVisible();
            } else if (e.key === 'c') {
                e.preventDefault();
                if (selectedItems.length) {
                    clipboard = { action: 'copy', items: selectedItems.slice() };
                    updateStatus(selectedItems.length + ' item(s) copied. Press Ctrl+V to paste here.');
                }
            } else if (e.key === 'x') {
                e.preventDefault();
                if (selectedItems.length) {
                    clipboard = { action: 'move', items: selectedItems.slice() };
                    updateStatus(selectedItems.length + ' item(s) cut. Press Ctrl+V to paste here.');
                }
            } else if (e.key === 'v') {
                e.preventDefault();
                if (clipboard && clipboard.items.length) {
                    doPasteClipboard();
                }
            }
        } else if (e.key === 'Delete') {
            e.preventDefault();
            if (selectedItems.length) doBulkDelete();
        }
    });
    $('#mkdirName').addEventListener('keydown', e => { if (e.key === 'Enter') doMkdir(); });
    $('#renameNew').addEventListener('keydown', e => { if (e.key === 'Enter') doRename(); });
    
    // Hidden files toggle
    const chkHidden = $('#chkHidden');
    if (chkHidden) {
        chkHidden.checked = showHidden;
        chkHidden.addEventListener('change', () => {
            showHidden = chkHidden.checked;
            localStorage.setItem('ncm_showHidden', showHidden ? '1' : '0');
            loadDir(currentPath);
        });
    }
    
    // Load initial
    loadDir('/');
});
