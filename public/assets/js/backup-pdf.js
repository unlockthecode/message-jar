/**
 * Photo pack — client-side PDF export (one PDF per jar).
 *
 * Runs on /admin/jar-photos.php. For each rendered message card:
 *   1. wait for its images (proxied, so same-origin → untainted canvas),
 *      with an automatic maxres → mq fallback for YouTube thumbs and a
 *      visible note if an image is gone from its host — a card never
 *      enters the PDF with an unloaded photo,
 *   2. html2canvas the card at 2x for crisp text,
 *   3. add the screenshot as one full page of a jsPDF document.
 * Then download the whole thing as `jar-<name>-<date>.pdf`.
 *
 * Speed notes:
 *   - ALL card images are pre-warmed in parallel up front, so the total
 *     image wait ≈ the slowest image, not the sum of them.
 *   - Captures run sequentially — html2canvas is single-threaded CPU
 *     work — but each one lands straight in the PDF, so there is no
 *     zip step at all.
 *   - Cards are drawn as PNG; jsPDF's `compress: true` shrinks the
 *     document without any extra work from us.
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

    // Diagnostic hook (also used by the QA driver): the export code ran.
    window.__photoExportReady = { total: 0, libs: {} };

    var data;
    try {
        data = JSON.parse(dataEl.textContent);
    } catch (err) {
        setStatus('The export data on this page is malformed — cannot continue.');
        return;
    }
    if (!data || !data.messages || !data.messages.length) {
        setStatus('The export data on this page has no messages to screenshot.');
        return;
    }

    var items = data.messages;
    var total = items.length;
    var pdfName = btn.getAttribute('data-pdf-name') || 'jar.pdf';
    var running = false;
    window.__photoExportReady = {
        total: total,
        pdfName: pdfName,
        libs: { html2canvas: typeof html2canvas, jspdf: typeof (window.jspdf && window.jspdf.jsPDF) }
    };

    // A4 in mm, with comfortable margins.
    var PAGE_W = 210;
    var PAGE_H = 297;
    var MARGIN = 15;
    var CONTENT_W = PAGE_W - MARGIN * 2;   // 180
    var CONTENT_H = PAGE_H - MARGIN * 2;   // 267

    function setStatus(text) { statusEl.textContent = text; }

    function setProgress(fraction) {
        if (fillEl) { fillEl.style.width = Math.round(fraction * 100) + '%'; }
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

    // How long a single image is allowed to take before we call it dead,
    // and how many times we try. The photos come through image-proxy.php,
    // which fetches them server-side; on free hosting one attempt can time
    // out while the next one succeeds, so a failed image is retried rather
    // than dropped — dropping photos is exactly what made old exports
    // text-only.
    var IMAGE_TIMEOUT_MS = 20000;
    var IMAGE_ATTEMPTS = 3;

    function retrySource(img, attempt) {
        // YouTube thumbnails try maxresdefault first, mqdefault second.
        var fallback = img.getAttribute('data-fallback-src');
        if (fallback && !img.getAttribute('data-fb-tried')) {
            img.setAttribute('data-fb-tried', '1');
            return fallback;
        }
        var src = img.getAttribute('src') || '';
        if (src === '') {
            return null;
        }
        return src + (src.indexOf('?') >= 0 ? '&' : '?') + 'r' + attempt;
    }

    function waitForImage(img) {
        return new Promise(function (resolve) {
            if (img.complete && img.naturalWidth > 0) {
                resolve();
                return;
            }

            var attempt = 0;
            var timer = null;
            var settled = false;

            function finish(ok) {
                if (settled) {
                    return;
                }
                settled = true;
                img.removeEventListener('load', onDone);
                img.removeEventListener('error', onDone);
                if (timer) {
                    clearTimeout(timer);
                    timer = null;
                }
                if (!ok) {
                    swapInMissingNote(img);
                }
                resolve();
            }

            function arm() {
                if (timer) {
                    clearTimeout(timer);
                }
                img.addEventListener('load', onDone);
                img.addEventListener('error', onDone);
                timer = setTimeout(onDone, IMAGE_TIMEOUT_MS);
            }

            function onDone() {
                attempt++;
                if (img.complete && img.naturalWidth > 0) {
                    finish(true);
                    return;
                }
                if (attempt >= IMAGE_ATTEMPTS) {
                    finish(false);
                    return;
                }
                var next = retrySource(img, attempt);
                if (!next) {
                    finish(false);
                    return;
                }
                arm();
                img.src = next;
            }

            arm();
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

    function jsPdfCtor() {
        return (window.jspdf && window.jspdf.jsPDF) ? window.jspdf.jsPDF : null;
    }

    // One message card = one page. The screenshot keeps its aspect
    // ratio, scaled to fit inside the content area; tall cards shrink,
    // short cards sit centred vertically. The first card fills the
    // document's initial page, later cards get their own.
    function addCardPage(pdf, canvas, isFirst) {
        var imgW = canvas.width;
        var imgH = canvas.height;
        if (!imgW || !imgH) {
            throw new Error('browser produced an empty screenshot');
        }
        var w = CONTENT_W;
        var h = CONTENT_W * imgH / imgW;
        if (h > CONTENT_H) {
            h = CONTENT_H;
            w = CONTENT_H * imgW / imgH;
        }
        var x = (PAGE_W - w) / 2;
        var y = MARGIN + (CONTENT_H - h) / 2;
        if (!isFirst) { pdf.addPage(); }
        pdf.addImage(canvas, 'PNG', x, y, w, h, undefined, 'FAST');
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

    function run() {
        if (running) { return; }
        var Pdf = jsPdfCtor();
        if (typeof html2canvas === 'undefined' || !Pdf) {
            setStatus('The export libraries did not load — reload the page and try again.');
            return;
        }

        running = true;
        btn.disabled = true;
        if (progressEl) { progressEl.hidden = false; }
        setStatus('Loading images…');
        setProgress(0);

        var pdf = new Pdf({ unit: 'mm', format: 'a4', orientation: 'portrait', compress: true });
        var done = 0;
        var pages = 0;
        var failedIds = [];
        var t0 = Date.now();

        // Make sure the webfonts are in before drawing any text.
        var fontsReady = (document.fonts && document.fonts.ready)
            ? Promise.resolve(document.fonts.ready)
            : Promise.resolve();

        var chain = fontsReady.then(prewarmAllImages);

        items.forEach(function (item, index) {
            chain = chain.then(function () {
                var el = document.getElementById('card-' + item.id);
                if (!el) {
                    failedIds.push(item.id);
                    done++;
                    setProgress(done / total);
                    return sleep(150);
                }
                return waitForImages(el)
                    .then(function () {
                        return html2canvas(el, {
                            scale: 2,
                            backgroundColor: null,
                            logging: false,
                            useCORS: false,
                            // html2canvas re-loads every <img> it draws and
                            // by default gives up after 15 s — silently,
                            // leaving the photo out of the picture. Through
                            // the proxy a slow fetch is normal, so wait as
                            // long as the image needs instead of dropping it.
                            imageTimeout: 0
                        });
                    })
                    .then(function (canvas) {
                        addCardPage(pdf, canvas, pages === 0);
                        pages++;
                    })
                    .catch(function () { failedIds.push(item.id); })
                    .then(function () {
                        done++;
                        setStatus('Capturing ' + Math.min(done + 1, total) + '/' + total + '…');
                        setProgress(done / total);
                        return sleep(150);
                    });
            });
        });

        chain
            .then(function () {
                if (pages === 0) {
                    throw new Error('no message could be screenshotted');
                }
                setStatus('Building the PDF…');
                return pdf.output('blob');
            })
            .then(function (blob) {
                saveBlob(blob, pdfName);
                // QA hook: lets tests assert on the result without
                // intercepting the download.
                window.__photoExport = {
                    pdfName: pdfName,
                    pdfBytes: blob.size,
                    total: total,
                    captured: total - failedIds.length,
                    pages: pdf.getNumberOfPages(),
                    failedIds: failedIds,
                    elapsedMs: Date.now() - t0
                };
                if (failedIds.length) {
                    setStatus('Done — ' + (total - failedIds.length) + ' of ' + total +
                        ' messages made it into the PDF. Could not screenshot message ' +
                        failedIds.join(', #') + '. Click the button again to retry.');
                } else {
                    setStatus('Done — PDF with ' + total + ' message' +
                        (total === 1 ? '' : 's') + ' downloaded. ❤');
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
