/**
 * Photo pack — client-side PNG export.
 *
 * Runs on /admin/jar-photos.php. For each rendered message card:
 *   1. wait for its images (proxied, so same-origin → untainted canvas),
 *   2. html2canvas the card at 2x for crisp text,
 *   3. add the PNG to a JSZip archive.
 * Then download the ZIP, with messages.json + backup.json + README.txt
 * inside.
 *
 * Speed notes (this replaces the old jar-export.js):
 *   - ALL card images are pre-warmed in parallel up front, instead of
 *     each capture waiting on its own images one card at a time. The
 *     browser fetches them concurrently, so total wait ≈ the slowest
 *     image rather than the sum of them — this was the old pipeline's
 *     bottleneck on shared hosting.
 *   - PNGs are STOREd (already compressed) and captures still run
 *     sequentially — html2canvas is single-threaded CPU work.
 *
 * ES5-friendly on purpose (matches jar.js), except Promises — any
 * browser that can run html2canvas has those.
 */
(function () {
    'use strict';

    var dataEl = document.getElementById('export-data');
    var btn = document.getElementById('capture-btn');
    var statusEl = document.getElementById('export-status');
    var progressEl = document.getElementById('export-progress');
    var fillEl = document.getElementById('export-progress-fill');

    if (!dataEl || !btn || !statusEl) { return; }

    var data;
    try {
        data = JSON.parse(dataEl.textContent);
    } catch (err) {
        setStatus('The export data on this page is malformed — cannot continue.');
        return;
    }
    if (!data || !data.messages || !data.messages.length) { return; }

    var items = data.messages;
    var total = items.length;
    var zipName = btn.getAttribute('data-zip-name') || 'jar-photos.zip';
    var jsonUrl = btn.getAttribute('data-json-url') || '';
    var running = false;

    function setStatus(text) { statusEl.textContent = text; }

    function setProgress(fraction) {
        if (fillEl) { fillEl.style.width = Math.round(fraction * 100) + '%'; }
    }

    function pad3(n) {
        n = String(n);
        while (n.length < 3) { n = '0' + n; }
        return n;
    }

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    // If an attached image fails to load (deleted from ImageKit, network
    // hiccup), swap in a visible note so the screenshot still makes sense.
    // YouTube thumbs carry a data-fallback-src (maxres → mq) tried first.
    function swapInMissingNote(img) {
        var note = document.createElement('div');
        note.className = 'export-img-missing';
        note.textContent = '📷 This image could not be loaded for the ' +
            'screenshot (it may have been removed from its host).';
        if (img.replaceWith) { img.replaceWith(note); }
        else if (img.parentNode) { img.parentNode.removeChild(img); }
    }

    function waitForImage(img) {
        return new Promise(function (resolve) {
            function cleanup() {
                img.onload = null;
                img.onerror = null;
            }
            function onLoad() { cleanup(); resolve(); }
            function onError() {
                var fb = img.getAttribute('data-fallback-src');
                if (fb && !img.getAttribute('data-fb-tried')) {
                    img.setAttribute('data-fb-tried', '1');
                    img.src = fb; // handlers stay armed for the retry
                    return;
                }
                cleanup();
                swapInMissingNote(img);
                resolve();
            }

            img.onload = onLoad;
            img.onerror = onError;

            // Images can finish (or fail) before we get here — check
            // first, or the handlers above would never fire.
            if (img.complete) {
                if (img.naturalWidth > 0) { cleanup(); resolve(); return; }
                onError(); // dead image or 404'd maxres thumb
            }
        });
    }

    function waitForImages(el) {
        var imgs = el.querySelectorAll('img');
        var waits = [];
        for (var i = 0; i < imgs.length; i++) { waits.push(waitForImage(imgs[i])); }
        return Promise.all(waits);
    }

    // Kick off every card's image loads at once — the browser runs
    // them concurrently through the proxy, and each proxied response
    // is cached, so the per-card waits below are instant afterwards.
    function prewarmAllImages() {
        var waits = [];
        for (var i = 0; i < items.length; i++) {
            var el = document.getElementById('card-' + items[i].id);
            if (el) { waits.push(waitForImages(el)); }
        }
        return Promise.all(waits);
    }

    // canvas.toBlob where available; toDataURL + base64 as a fallback
    // for the odd old browser.
    function canvasToPng(canvas) {
        return new Promise(function (resolve) {
            if (canvas.toBlob) {
                canvas.toBlob(function (blob) { resolve({ blob: blob }); }, 'image/png');
            } else {
                var url = canvas.toDataURL('image/png');
                resolve({ base64: url.substring(url.indexOf(',') + 1) });
            }
        });
    }

    function captureOne(zip, item, index) {
        var el = document.getElementById('card-' + item.id);
        if (!el) {
            return Promise.reject(new Error('card #' + item.id + ' is missing from the page'));
        }
        return waitForImages(el)
            .then(function () {
                return html2canvas(el, {
                    scale: 2,            // 2x so text stays crisp
                    backgroundColor: null, // let the wrap's own background show
                    logging: false,
                    useCORS: false       // images are same-origin via the proxy
                });
            })
            .then(canvasToPng)
            .then(function (png) {
                var name = pad3(index + 1) + '-message-' + item.id + '.png';
                item.png = name;
                if (png.base64) {
                    zip.file(name, png.base64, { base64: true, compression: 'STORE' });
                } else if (png.blob) {
                    // PNGs are already compressed — STORE avoids wasted CPU.
                    zip.file(name, png.blob, { compression: 'STORE' });
                } else {
                    throw new Error('browser refused to encode a PNG for #' + item.id);
                }
            });
    }

    function saveBlob(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        document.body.appendChild(a);
        a.click();
        setTimeout(function () {
            URL.revokeObjectURL(url);
            a.remove();
        }, 5000);
    }

    // The restorable JSON backup for this jar rides along in the zip.
    // Optional: if it cannot be fetched (expired session, network), the
    // photo pack is still complete — messages.json has the raw data.
    function fetchRestorableJson(zip) {
        if (!jsonUrl || typeof fetch === 'undefined') {
            return Promise.resolve(false);
        }
        return fetch(jsonUrl, { credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) { return false; }
                return res.text();
            })
            .then(function (text) {
                if (!text) { return false; }
                JSON.parse(text); // only ship it if it parses
                zip.file('backup.json', text);
                return true;
            })
            .catch(function () { return false; });
    }

    function readmeText(includedBackupJson) {
        var jarName = data.jar ? (data.jar.name || '?') : '?';
        var lines = [
            'Message Jar — photo pack',
            '========================',
            '',
            'Jar: ' + jarName + (data.jar && data.jar.id ? ' (id ' + data.jar.id + ')' : ''),
            'Exported: ' + (data.exported_at || ''),
            'Messages: ' + total,
            '',
            'Each PNG is a screenshot of one message, rendered exactly as it',
            'appears on the site: the message text, any attached image, and a',
            'thumbnail for any attached YouTube video.',
            '',
            'messages.json contains the underlying data for every message,',
            'including the original ImageKit / YouTube URLs, so nothing is lost.'
        ];
        lines.push(includedBackupJson
            ? 'backup.json is a full restorable backup of this jar — upload it'
              + ' on the Backup & restore page to bring it back.'
            : 'backup.json could not be added (it is fetched from the server at'
              + ' export time) — use the Backup & restore page to download one.');
        lines.push(
            '',
            'The file number is the message order in the jar; the number',
            'after "message-" is the database id.'
        );
        return lines.join('\n');
    }

    function run() {
        if (running) { return; }
        if (typeof html2canvas === 'undefined' || typeof JSZip === 'undefined') {
            setStatus('The export libraries did not load — reload the page and try again.');
            return;
        }

        running = true;
        btn.disabled = true;
        if (progressEl) { progressEl.hidden = false; }
        setStatus('Loading images…');
        setProgress(0);

        var zip = new JSZip();
        var done = 0;
        var failedIds = [];
        var t0 = Date.now();

        // Make sure the webfonts are in before drawing any text.
        var fontsReady = (document.fonts && document.fonts.ready)
            ? Promise.resolve(document.fonts.ready)
            : Promise.resolve();

        var chain = fontsReady.then(prewarmAllImages);

        items.forEach(function (item, index) {
            chain = chain.then(function () {
                return captureOne(zip, item, index)
                    .then(function () { item.png_captured = true; })
                    .catch(function () { failedIds.push(item.id); })
                    .then(function () {
                        done++;
                        setStatus('Capturing ' + Math.min(done + 1, total) + '/' + total + '…');
                        setProgress(done / total);
                        // Small breather between captures: keeps the page
                        // responsive.
                        return sleep(150);
                    });
            });
        });

        var hadBackupJson = false;
        chain
            .then(function () {
                setStatus('Zipping ' + total + ' screenshot' + (total === 1 ? '' : 's') + '…');
                return fetchRestorableJson(zip).then(function (ok) {
                    hadBackupJson = ok;
                });
            })
            .then(function () {
                zip.file('messages.json', JSON.stringify(data, null, 2));
                zip.file('README.txt', readmeText(hadBackupJson));
                return zip.generateAsync({ type: 'blob' });
            })
            .then(function (blob) {
                saveBlob(blob, zipName);
                // QA hook: lets tests assert on the result without
                // intercepting the download.
                window.__photoExport = {
                    zipName: zipName,
                    zipBytes: blob.size,
                    total: total,
                    captured: total - failedIds.length,
                    failedIds: failedIds,
                    elapsedMs: Date.now() - t0,
                    includedBackupJson: hadBackupJson
                };
                if (failedIds.length) {
                    setStatus('Done — captured ' + (total - failedIds.length) + ' of ' + total +
                        '. Could not screenshot message ' + failedIds.join(', #') +
                        '. Click the button again to retry just those.');
                } else {
                    setStatus('Done — ' + total + ' PNG' + (total === 1 ? '' : 's') +
                        ' downloaded. ❤');
                }
            })
            .catch(function (err) {
                window.__photoExport = { error: (err && err.message) || 'unknown error' };
                setStatus('Export failed: ' + (err && err.message ? err.message : 'unknown error') +
                    '. Nothing was downloaded — you can try again.');
            })
            .then(function () {
                running = false;
                btn.disabled = false;
            });
    }

    btn.addEventListener('click', run);
})();
