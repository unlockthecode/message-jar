/**
 * Photo album — client-side PDF export (one album PDF per jar).
 *
 * Runs on /admin/jar-photos.php. The PDF reads like a keepsake album:
 *
 *   1. A COVER page drawn with jsPDF vectors — the jar's emoji, name and
 *      theme colour on a tinted page. Vector = a few hundred bytes, so
 *      the prettiest page costs nothing.
 *   2. Every message card flows onto shared album pages (2–3 short
 *      cards per page instead of one card per page), each in a white
 *      polaroid frame with its date as the caption and the jar name +
 *      page number in the footer.
 *
 * Fidelity: cards are still screenshots of the exact HTML the site
 * renders (emoji, fonts, bubbles and all). The size/speed win comes
 * from HOW they are rasterised:
 *   - scale 1.5 instead of 2 (text on a keepsake reads fine; photos
 *     are limited by their own resolution anyway),
 *   - JPEG instead of PNG — a card's background is opaque, so no
 *     transparency is lost, and JPEG is both ~10x smaller and much
 *     faster to produce than PNG's deflate.
 * Measured on a 7-message jar (same browser, both versions): 4.25 MB
 * across 7 pages (scale-2 PNG, one page per card) → 0.43 MB across
 * 4 pages — cover + shared album pages (scale-1.5 JPEG). About 10x
 * smaller and 3 fewer pages; capture time stays roughly the same
 * because the rasterisation dominates, not the encoding.
 *
 * Robustness (unchanged from the previous exporter): every card image
 * is pre-warmed in parallel up front, retried through the proxy, with
 * a maxres → mq fallback for YouTube thumbs and a visible note if a
 * photo is gone from its host — a card never enters the album with an
 * unloaded photo.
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
    var cardsEl = document.querySelector('.export-cards');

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
        setStatus('The export data on this page has no messages to photograph.');
        return;
    }

    var items = data.messages;
    var jar = data.jar || {};
    var jarName = data.jar_name || jar.name || 'My jar';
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

    // Album raster settings: 1.5x + JPEG q0.85 keeps cards readable while
    // cutting bytes roughly tenfold versus the old scale-2 PNG pages.
    var CAPTURE_SCALE = 1.5;
    var JPEG_QUALITY = 0.85;

    // Polaroid frame geometry (mm) — shared by the height estimator and
    // the actual draw so the flow layout never guesses wrong.
    var FRAME_PAD = 5;
    var CAPTION_H = 9;
    var CARD_GAP = 9;
    var MAX_PHOTO_H = 200;

    function setStatus(text) { statusEl.textContent = text; }

    function setProgress(fraction) {
        if (fillEl) { fillEl.style.width = Math.round(fraction * 100) + '%'; }
    }

    function sleep(ms) {
        return new Promise(function (resolve) { setTimeout(resolve, ms); });
    }

    // ---- colour helpers -------------------------------------------------

    // "#e05f8f" → [224, 95, 143]; falls back to the brand pink when the
    // jar has no usable colour.
    function parseHex(hex) {
        var m = /^#([0-9a-f]{6})$/i.exec(String(hex || '').trim());
        if (!m) { return null; }
        return [
            parseInt(m[1].slice(0, 2), 16),
            parseInt(m[1].slice(2, 4), 16),
            parseInt(m[1].slice(4, 6), 16)
        ];
    }

    var jarColor = parseHex(cardsEl ? cardsEl.getAttribute('data-jar-color') : null) ||
                   parseHex(jar.theme_color) || [224, 95, 143];

    // Mix the jar colour toward white — amount 0.9 = a very light tint.
    function tint(amount) {
        return [
            Math.round(jarColor[0] + (255 - jarColor[0]) * amount),
            Math.round(jarColor[1] + (255 - jarColor[1]) * amount),
            Math.round(jarColor[2] + (255 - jarColor[2]) * amount)
        ];
    }

    // ---- date helpers ---------------------------------------------------

    var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
                  'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    // "2026-12-26 14:33:21" (or ISO) → "Dec 26, 2026"; falls back to the
    // raw string so an odd value never breaks the export.
    function shortDate(value) {
        var s = String(value || '');
        var m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s);
        if (!m) { return s; }
        return MONTHS[(parseInt(m[2], 10) || 1) - 1] + ' ' +
               parseInt(m[3], 10) + ', ' + m[1];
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

    // The cover's emoji: jsPDF core fonts cannot draw emoji, so we render
    // it once onto a transparent canvas with the browser's real emoji
    // font and embed that little PNG (a few KB at most).
    function emojiImageData(emoji, px) {
        var size = px || 128;
        var canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        var ctx = canvas.getContext('2d');
        if (!ctx) { return null; }
        ctx.font = Math.round(size * 0.8) + 'px sans-serif';
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(emoji || '💌', size / 2, size / 2 + size * 0.04);
        try {
            return canvas.toDataURL('image/png');
        } catch (err) {
            return null;
        }
    }

    // ---- the cover page (all vector + the emoji PNG) --------------------

    function drawCover(pdf) {
        var light = tint(0.88);   // page wash
        var mid = tint(0.35);     // rule + frame accents

        pdf.setFillColor(light[0], light[1], light[2]);
        pdf.rect(0, 0, PAGE_W, PAGE_H, 'F');

        // White keepsake card floating on the tint.
        var cardW = 158;
        var cardH = 168;
        var cardX = (PAGE_W - cardW) / 2;
        var cardY = 46;
        pdf.setFillColor(255, 255, 255);
        pdf.setDrawColor(mid[0], mid[1], mid[2]);
        pdf.setLineWidth(0.6);
        pdf.roundedRect(cardX, cardY, cardW, cardH, 6, 6, 'FD');

        // Jar emoji, drawn from a tiny canvas raster of the real glyph.
        var emojiImg = emojiImageData(jar.emoji || '💌', 128);
        if (emojiImg) {
            pdf.addImage(emojiImg, 'PNG', PAGE_W / 2 - 16, cardY + 12, 32, 32);
        }

        // Jar name, wrapped, in the jar's own colour.
        pdf.setFont('helvetica', 'bold');
        pdf.setFontSize(26);
        pdf.setTextColor(jarColor[0], jarColor[1], jarColor[2]);
        var nameLines = pdf.splitTextToSize(jarName, cardW - 24);
        var nameY = cardY + 60;
        pdf.text(nameLines, PAGE_W / 2, nameY, { align: 'center' });
        var cursorY = nameY + nameLines.length * 11;

        // Short rule under the name.
        pdf.setDrawColor(mid[0], mid[1], mid[2]);
        pdf.setLineWidth(0.8);
        pdf.line(PAGE_W / 2 - 16, cursorY + 2, PAGE_W / 2 + 16, cursorY + 2);
        cursorY += 12;

        // Jar description, if the keeper wrote one (capped at 4 lines).
        var desc = String(jar.description || '').trim();
        if (desc) {
            pdf.setFont('helvetica', 'italic');
            pdf.setFontSize(10.5);
            pdf.setTextColor(110, 110, 110);
            var descLines = pdf.splitTextToSize(desc, cardW - 28).slice(0, 4);
            pdf.text(descLines, PAGE_W / 2, cursorY, { align: 'center' });
            cursorY += descLines.length * 5.4 + 4;
        }

        // Counts + export date, anchored near the card's bottom edge.
        var photoCount = 0;
        for (var i = 0; i < items.length; i++) {
            if (items[i].image_url || items[i].youtube_id) { photoCount++; }
        }
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(9.5);
        pdf.setTextColor(130, 130, 130);
        var summary = items.length + ' message' + (items.length === 1 ? '' : 's') +
            (photoCount ? ' · ' + photoCount + ' with photos' : '') +
            ' · exported ' + shortDate(data.exported_at);
        pdf.text(summary, PAGE_W / 2, Math.max(cursorY + 8, cardY + cardH - 12),
            { align: 'center' });

        pdf.setFontSize(8.5);
        pdf.setTextColor(160, 160, 160);
        pdf.text('a little album, made with love', PAGE_W / 2, PAGE_H - 14,
            { align: 'center' });
    }

    // ---- shared album pages ----------------------------------------------

    // One captured card becomes a polaroid: white frame, the screenshot
    // inside, "#id · date" as the caption. Returns the frame's total
    // height in mm for the flow layout.
    function drawPolaroid(pdf, img, item, x, y) {
        var imgW = img.width;
        var imgH = img.height;
        if (!imgW || !imgH) {
            throw new Error('browser produced an empty screenshot');
        }

        var photoW = CONTENT_W;
        var photoH = CONTENT_W * imgH / imgW;
        if (photoH > MAX_PHOTO_H) {
            photoH = MAX_PHOTO_H;
            photoW = photoH * imgW / imgH;
        }

        var frameW = photoW + FRAME_PAD * 2;
        var frameH = photoH + FRAME_PAD + CAPTION_H;
        var edge = tint(0.6);

        // Frame + a hairline in the jar tint so it reads on white pages.
        pdf.setFillColor(255, 255, 255);
        pdf.setDrawColor(edge[0], edge[1], edge[2]);
        pdf.setLineWidth(0.4);
        pdf.roundedRect(x, y, frameW, frameH, 2.5, 2.5, 'FD');

        // The JPEG data URL was encoded once at capture time; 'FAST'
        // skips another heavy transform here.
        pdf.addImage(img, 'JPEG', x + FRAME_PAD, y + FRAME_PAD, photoW, photoH,
            undefined, 'FAST');

        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(8.5);
        pdf.setTextColor(140, 140, 140);
        pdf.text('#' + item.id + ' · ' + shortDate(item.created_at),
            x + frameW / 2, y + frameH - 3, { align: 'center' });

        return frameH;
    }

    // Footer for every album page: jar name left, page number right.
    function drawPageFooter(pdf, pageNum) {
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(8);
        pdf.setTextColor(170, 170, 170);
        pdf.text(jarName, MARGIN, PAGE_H - 8);
        pdf.text(String(pageNum), PAGE_W - MARGIN, PAGE_H - 8, { align: 'right' });
        // A small rule in the jar colour ties the pages back to the cover.
        pdf.setDrawColor(jarColor[0], jarColor[1], jarColor[2]);
        pdf.setLineWidth(0.5);
        pdf.line(PAGE_W - MARGIN - 12, PAGE_H - 6.2, PAGE_W - MARGIN, PAGE_H - 6.2);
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
        var pages = 1;   // the cover
        var placed = 0;
        var failedIds = [];
        var y = MARGIN + 6;   // flow cursor on the current album page
        var t0 = Date.now();

        drawCover(pdf);
        // Cards start on a fresh page — the cover keeps its own design
        // and never carries the album footer.
        pdf.addPage();
        pages++;

        // Make sure the webfonts are in before drawing any text.
        var fontsReady = (document.fonts && document.fonts.ready)
            ? Promise.resolve(document.fonts.ready)
            : Promise.resolve();

        var chain = fontsReady.then(prewarmAllImages);

        items.forEach(function (item) {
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
                            scale: CAPTURE_SCALE,
                            backgroundColor: '#ffffff',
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
                        // JPEG-encode exactly once: jsPDF passes JPEG
                        // through untouched, so this is the size that
                        // lands in the PDF — and encoding here (not per
                        // page) keeps the album draw below to one
                        // addImage call.
                        var jpeg = canvas.toDataURL('image/jpeg', JPEG_QUALITY);
                        var img = new Image();
                        img.src = jpeg;
                        return new Promise(function (resolve, reject) {
                            img.onload = function () { resolve(img); };
                            img.onerror = function () { reject(new Error('jpeg decode failed')); };
                        });
                    })
                    .then(function (img) {
                        var h = img.height * (CONTENT_W / img.width);
                        if (h > MAX_PHOTO_H) { h = MAX_PHOTO_H; }
                        var frameH = h + FRAME_PAD + CAPTION_H;
                        if (y + frameH > PAGE_H - MARGIN) {
                            drawPageFooter(pdf, pages);
                            pdf.addPage();
                            pages++;
                            y = MARGIN + 6;
                        }
                        var frameW = CONTENT_W + FRAME_PAD * 2;
                        drawPolaroid(pdf, img, item, (PAGE_W - frameW) / 2, y);
                        y += frameH + CARD_GAP;
                        placed++;
                    })
                    .catch(function () { failedIds.push(item.id); })
                    .then(function () {
                        done++;
                        setStatus('Photographing ' + Math.min(done + 1, total) + '/' + total + '…');
                        setProgress(done / total);
                        return sleep(150);
                    });
            });
        });

        chain
            .then(function () {
                if (placed === 0 && failedIds.length === total) {
                    throw new Error('no message could be photographed');
                }
                drawPageFooter(pdf, pages);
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
                        ' messages made it into the album. Could not photograph message ' +
                        failedIds.join(', #') + '. Click the button again to retry.');
                } else {
                    setStatus('Done — album PDF with ' + total + ' message' +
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
