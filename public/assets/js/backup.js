/*
 * Backup & restore — admin page wiring.
 *
 * Exports stream through fetch() so the progress bar tracks real bytes;
 * restores upload via XHR (upload progress) and then show the validation
 * report before anything is written.
 */
(function () {
    'use strict';

    var root = document.getElementById('backup-admin');
    if (!root) return;

    var csrf = root.getAttribute('data-csrf') || '';

    /* ── Export ─────────────────────────────────────────────── */

    var exportBtn     = document.getElementById('export-full');
    var exportBar     = document.getElementById('export-progress');
    var exportFill    = document.getElementById('export-progress-fill');
    var exportStatus  = document.getElementById('export-status');

    if (exportBtn) {
        exportBtn.addEventListener('click', function () {
            downloadBackup(exportBtn.getAttribute('data-url'));
        });
    }

    function downloadBackup(url) {
        setBusy(exportBtn, true);
        exportBar.hidden = false;
        setBar(exportFill, 0);
        exportStatus.textContent = 'Preparing backup…';

        fetch(url, { credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) throw new Error('Download failed (HTTP ' + res.status + ').');
                var name = 'message-jar-backup.json';
                var dispo = res.headers.get('Content-Disposition') || '';
                var match = /filename="([^"]+)"/.exec(dispo);
                if (match) name = match[1];
                var total = parseInt(res.headers.get('Content-Length') || '0', 10);

                if (!res.body || !window.ReadableStream) return res.blob().then(function (b) { return [b, name]; });

                var reader = res.body.getReader();
                var chunks = [];
                var received = 0;
                function pump() {
                    return reader.read().then(function (step) {
                        if (step.done) return null;
                        chunks.push(step.value);
                        received += step.value.length;
                        if (total > 0) setBar(exportFill, Math.round(received / total * 100));
                        exportStatus.textContent = formatBytes(received) + ' downloaded…';
                        return pump();
                    });
                }
                return pump().then(function () {
                    return [new Blob(chunks, { type: 'application/json' }), name];
                });
            })
            .then(function (pair) {
                if (!pair) return;
                var blob = pair[0];
                var name = pair[1];
                var url2 = URL.createObjectURL(blob);
                var a = document.createElement('a');
                a.href = url2;
                a.download = name;
                document.body.appendChild(a);
                a.click();
                a.remove();
                setTimeout(function () { URL.revokeObjectURL(url2); }, 5000);
                setBar(exportFill, 100);
                exportStatus.textContent = 'Saved ' + name + ' (' + formatBytes(blob.size) + '). Keep it somewhere safe.';
            })
            .catch(function (err) {
                exportBar.hidden = true;
                exportStatus.textContent = err && err.message ? err.message : 'Download failed.';
            })
            .finally(function () { setBusy(exportBtn, false); });
    }

    /* ── Restore: pick file, validate, then apply ────────────── */

    var fileInput   = document.getElementById('restore-file');
    var checkBtn    = document.getElementById('restore-check');
    var uploadBar   = document.getElementById('upload-progress');
    var uploadFill  = document.getElementById('upload-progress-fill');
    var uploadStat  = document.getElementById('upload-status');
    var reportBox   = document.getElementById('restore-report');
    var form        = document.getElementById('restore-form');
    var applyBtn    = document.getElementById('restore-apply');
    var restoreBar  = document.getElementById('restore-progress');
    var restoreStat = document.getElementById('restore-status');
    var usersRow    = document.getElementById('restore-users-row');

    var uploadLimit = parseInt(root.getAttribute('data-upload-limit') || '0', 10);
    var lastResult  = null;

    if (!fileInput) return;

    fileInput.addEventListener('change', function () {
        reportBox.hidden = true;
        form.hidden = true;
        applyBtn.disabled = true;
        uploadStat.textContent = '';

        var file = fileInput.files && fileInput.files[0];
        if (!file) { checkBtn.disabled = true; return; }
        checkBtn.disabled = false;

        if (uploadLimit > 0 && file.size > uploadLimit) {
            checkBtn.disabled = true;
            uploadStat.textContent = 'That file is ' + formatBytes(file.size) +
                ' — this server accepts uploads up to ' + formatBytes(uploadLimit) + '.';
            return;
        }
        uploadStat.textContent = file.name + ' (' + formatBytes(file.size) + ') ready to check.';
    });

    checkBtn.addEventListener('click', function () {
        var file = fileInput.files && fileInput.files[0];
        if (!file) return;
        sendBackup(file, 'validate', {}, function (res) {
            lastResult = res;
            renderReport(res);
        });
    });

    function mode() {
        var checked = form.querySelector('input[name="restore-mode"]:checked');
        return checked ? checked.value : 'replace';
    }

    // "Also restore accounts" only makes sense when replacing everything.
    form.addEventListener('change', function (e) {
        if (e.target && e.target.name === 'restore-mode') {
            usersRow.hidden = mode() !== 'replace';
        }
    });

    applyBtn.addEventListener('click', function () {
        var file = fileInput.files && fileInput.files[0];
        if (!file || !lastResult || !lastResult.ok) return;

        var chosenMode = mode();
        if (chosenMode === 'replace' && !window.confirm(
            'This will DELETE every jar and message currently on the site and replace them with the backup. ' +
            'This cannot be undone. Continue?'
        )) {
            return;
        }

        var opts = { mode: chosenMode };
        if (chosenMode === 'replace' && document.getElementById('restore-users').checked) {
            opts.users = '1';
        }

        setBusy(applyBtn, true);
        restoreBar.hidden = false;
        restoreStat.textContent = 'Restoring… do not close this page.';

        sendBackup(file, 'restore', opts, function (res) {
            restoreBar.hidden = true;
            restoreStat.textContent = res.ok && res.message ? res.message : '';
            if (res.ok) {
                reportBox.hidden = true;
                form.hidden = true;
                applyBtn.disabled = true;
            } else {
                renderReport(res);
            }
        }, function () {
            restoreBar.hidden = true;
            restoreStat.textContent = '';
            setBusy(applyBtn, false);
        });
    });

    /* ── Shared plumbing ────────────────────────────────────── */

    function sendBackup(file, action, extra, onDone, onFail) {
        var data = new FormData();
        data.append('action', action);
        data.append('backup', file, file.name);
        data.append('_csrf', csrf);
        for (var key in extra) {
            if (Object.prototype.hasOwnProperty.call(extra, key)) data.append(key, extra[key]);
        }

        var xhr = new XMLHttpRequest();
        xhr.open('POST', '/admin/backup-restore.php');
        xhr.setRequestHeader('X-CSRF-Token', csrf);

        if (action === 'validate') {
            setBusy(checkBtn, true);
            uploadBar.hidden = false;
            setBar(uploadFill, 0);
            uploadStat.textContent = 'Uploading and checking…';
        }

        xhr.upload.addEventListener('progress', function (e) {
            if (e.lengthComputable && action === 'validate') {
                setBar(uploadFill, Math.round(e.loaded / e.total * 100));
            }
        });

        xhr.addEventListener('load', function () {
            var res = null;
            try { res = JSON.parse(xhr.responseText); } catch (e) { /* fall through */ }
            if (!res) {
                res = { ok: false, errors: ['Unexpected server response (HTTP ' + xhr.status + ').'], warnings: [], report: [] };
            }
            if (action === 'validate') {
                uploadBar.hidden = res.ok ? true : false;
                if (res.ok) uploadStat.textContent = 'Checked — looks good.';
                setBusy(checkBtn, false);
            }
            onDone(res);
        });

        xhr.addEventListener('error', function () {
            if (action === 'validate') {
                uploadBar.hidden = true;
                uploadStat.textContent = 'The upload failed — check your connection and try again.';
                setBusy(checkBtn, false);
            } else if (onFail) {
                onFail();
            }
            onDone({ ok: false, errors: ['The upload failed — check your connection and try again.'], warnings: [], report: [] });
        });

        xhr.send(data);
    }

    function renderReport(res) {
        var html = '';
        var good = res.ok;
        var r = res.report || {};

        html += '<div class="alert ' + (good ? 'success' : 'error') + '">';
        html += good ? '<strong>This backup looks valid.</strong>' : '<strong>This backup cannot be restored.</strong>';
        html += '</div>';

        if (r.scope) {
            var rows = [];
            rows.push(['Scope', r.scope === 'jar' ? ('Single jar — ' + (r.jar_name || ('#' + r.jar_id))) : 'Complete site backup']);
            if (r.exported_at) {
                var d = new Date(r.exported_at);
                rows.push(['Exported', isNaN(d.getTime()) ? r.exported_at : d.toLocaleString()]);
            }
            if (r.checksum_ok === true)  rows.push(['Integrity', 'Checksum verified ✓']);
            if (r.checksum_ok === false) rows.push(['Integrity', 'Checksum MISMATCH']);
            var c = r.counts || {};
            rows.push(['Contains', (c.jars || 0) + ' jars, ' + (c.messages || 0) + ' messages, ' +
                (c.message_views || 0) + ' view records' + (c.users ? ', ' + c.users + ' accounts' : '')]);
            var a = r.attachments || {};
            if ((a.images || 0) + (a.youtube || 0) + (a.links || 0) > 0) {
                rows.push(['Attachments', (a.images || 0) + ' images, ' + (a.youtube || 0) + ' YouTube videos, ' + (a.links || 0) + ' links']);
            }
            html += '<table class="backup-table report-table"><tbody>';
            for (var i = 0; i < rows.length; i++) {
                html += '<tr><th>' + escapeHtml(rows[i][0]) + '</th><td>' + escapeHtml(rows[i][1]) + '</td></tr>';
            }
            html += '</tbody></table>';
        }

        var list = function (items, cls) {
            if (!items || !items.length) return '';
            var out = '<ul class="backup-issue-list ' + cls + '">';
            for (var i = 0; i < items.length && i < 12; i++) out += '<li>' + escapeHtml(items[i]) + '</li>';
            if (items.length > 12) out += '<li>… and ' + (items.length - 12) + ' more</li>';
            return out + '</ul>';
        };
        html += list(res.errors, 'issues-errors');
        html += list(res.warnings, 'issues-warnings');

        reportBox.innerHTML = html;
        reportBox.hidden = false;

        form.hidden = !good;
        applyBtn.disabled = !good;
        if (good) {
            var note = document.getElementById('restore-note');
            if (note) {
                note.textContent = r.scope === 'jar'
                    ? 'Restoring this single-jar backup only touches that jar.'
                    : 'A replace wipes current content — download a fresh backup first if unsure.';
            }
        }
    }

    function setBusy(btn, busy) {
        if (!btn) return;
        btn.disabled = busy;
        var prev = btn.getAttribute('data-label');
        if (busy) {
            btn.setAttribute('data-label', btn.textContent);
            btn.textContent = 'Working…';
        } else if (prev) {
            btn.textContent = prev;
            btn.removeAttribute('data-label');
        }
    }

    function setBar(fill, pct) {
        if (fill) fill.style.width = pct + '%';
    }

    function formatBytes(bytes) {
        if (bytes < 1024) return bytes + ' B';
        if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return (bytes / (1024 * 1024)).toFixed(2) + ' MB';
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }
})();
