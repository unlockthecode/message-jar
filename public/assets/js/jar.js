(() => {
    'use strict';
    // Detect visitor timezone and store it in a cookie
    // The server reads this cookie and formats timestamps in the
    // visitor's local timezone. Falls back to DISPLAY_TZ if absent.
    (function () {
        try {
            if (typeof Intl === 'undefined' || !Intl.DateTimeFormat) return;
            var tz = Intl.DateTimeFormat().resolvedOptions().timeZone;
            if (!tz) return;
        
            // Only write the cookie if it's different from what's there,
            // so we don't bust caches unnecessarily.
            var existing = document.cookie
                .split('; ')
                .find(function (c) { return c.indexOf('visitor_tz=') === 0; });
            var current = existing ? decodeURIComponent(existing.slice(11)) : '';
            if (current === tz) return;
        
            document.cookie = 'visitor_tz=' + encodeURIComponent(tz)
                + ';path=/;max-age=31536000;SameSite=Lax';
        } catch (e) { /* noop */ }
    })();
    // ── Collapsible jar groups (admin) ─────────────────────────
    (function () {
        var groups = document.querySelectorAll('.jar-group');
        if (!groups.length) return;

        groups.forEach(function (group) {
            var toggle = group.querySelector('.jar-group-toggle');
            var body   = group.querySelector('.jar-group-body');
            if (!toggle || !body) return;

            var key = group.dataset.storeKey || '';

            // Restore persisted state.
            var collapsed = false;
            try {
                collapsed = localStorage.getItem(key) === '1';
            } catch (e) { /* private mode, etc. */ }

            function setState(isCollapsed) {
                if (isCollapsed) {
                    group.classList.add('is-collapsed');
                    toggle.setAttribute('aria-expanded', 'false');
                } else {
                    group.classList.remove('is-collapsed');
                    toggle.setAttribute('aria-expanded', 'true');
                }
            }

            setState(collapsed);

            toggle.addEventListener('click', function () {
                var nowCollapsed = !group.classList.contains('is-collapsed');
                setState(nowCollapsed);
                try {
                    localStorage.setItem(key, nowCollapsed ? '1' : '0');
                } catch (e) { /* noop */ }
            });
        });
    })();

    // ── Apply jar colors from data-jar-color attributes ──────────
    // Runs BEFORE the .jar-page check so it also fires on the
    // dashboard where there is no .jar-page element.
    document.querySelectorAll('[data-jar-color]').forEach(function (el) {
        var c = el.dataset.jarColor;
        if (c) el.style.setProperty('--jar-color', c);
    });

    // ── ImageKit upload widget (admin message editor) ──────────
    (function () {
        var urlInput  = document.getElementById('image-url-input');
        var fileInput = document.getElementById('image-file-input');
        var uploadBtn = document.getElementById('image-upload-btn');
        var statusEl  = document.getElementById('image-upload-status');
        var previewEl = document.getElementById('image-upload-preview');

        // Guard FIRST — the widget only exists on the message editor page.
        if (!urlInput || !fileInput || !uploadBtn) return;

        // The form that owns this upload UI; its hidden jar_id/id
        // inputs tell the auth endpoint which jar and card the upload
        // belongs to, so files land organised in ImageKit as
        // /<jar-slug>/<jar_slug>_message_<n>.<ext>.
        var formEl    = urlInput.closest('form');

        var csrf  = formEl ? formEl.dataset.csrf : '';
        var jarEl = formEl ? formEl.querySelector('input[name="jar_id"]') : null;
        var msgEl = formEl ? formEl.querySelector('input[name="id"]') : null;
    
        function setStatus(msg, isError) {
            if (!statusEl) return;
            statusEl.textContent = msg;
            statusEl.style.color = isError ? '#a4133c' : '';
        }
    
        function showPreview(url) {
            if (!previewEl) return;
            previewEl.innerHTML = '';
            if (!url) return;
            var img = document.createElement('img');
            img.src = url;
            img.alt = '';
            img.loading = 'lazy';
            img.style.maxWidth = '200px';
            img.style.borderRadius = '10px';
            img.style.marginTop = '.5rem';
            img.style.border = '2px solid var(--pink-soft)';
            previewEl.appendChild(img);
        }
    
        urlInput.addEventListener('input', function () {
            showPreview(urlInput.value.trim());
        });
        showPreview(urlInput.value.trim());
    
        uploadBtn.addEventListener('click', function () {
            fileInput.click();
        });
    
        // Extension for the upload's file name: trust the browser's MIME
        // type first (pasted images often have meaningless file names),
        // then a known-extension whitelist from the name.
        function fileExt(file) {
            var byMime = {
                'image/png': 'png',
                'image/jpeg': 'jpg',
                'image/gif': 'gif',
                'image/webp': 'webp',
                'image/avif': 'avif',
                'image/bmp': 'bmp',
                'image/svg+xml': 'svg',
            };
            if (file.type && byMime[file.type]) return byMime[file.type];
            var parts = file.name.split('.');
            var ext = parts.length > 1 ? parts.pop().toLowerCase() : '';
            var known = ['png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp',
                         'avif', 'svg', 'heic', 'heif', 'tiff'];
            return known.indexOf(ext) !== -1 ? ext : '';
        }

        fileInput.addEventListener('change', async function () {
            var file = fileInput.files && fileInput.files[0];
            if (!file) return;
        
            setStatus('Requesting upload credentials…');
            uploadBtn.disabled = true;
        
            try {
                var authRes = await fetch('/admin/imagekit-auth.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'X-CSRF-Token': csrf },
                    body: new URLSearchParams({
                        jar_id: jarEl ? jarEl.value : '',
                        id:     msgEl ? msgEl.value : '',
                    }),
                });
                if (!authRes.ok) throw new Error('Auth failed: ' + authRes.status);
                var auth = await authRes.json();
                if (!auth.ok) throw new Error(auth.error || 'Auth failed');
            
                setStatus('Uploading…');

                // Server-chosen destination: files are organised per jar
                // and card — /<jar name>/<jar_slug>_message_<n>.<ext>.
                var ext = fileExt(file);
                var fileName = auth.uploadName
                    ? auth.uploadName + (ext ? '.' + ext : '')
                    : file.name;
                var folder = auth.uploadFolder || '/messages';
            
                var fd = new FormData();
                fd.append('file', file);
                fd.append('fileName', fileName);
                fd.append('publicKey', auth.publicKey);
                fd.append('token', auth.token);
                fd.append('expire', String(auth.expire));
                fd.append('signature', auth.signature);
                // On a name clash (e.g. re-uploading an image for the same
                // card) ImageKit appends a small suffix rather than
                // overwriting the old file.
                fd.append('useUniqueFileName', 'true');
                fd.append('folder', folder);
            
                var upRes = await fetch('https://upload.imagekit.io/api/v1/files/upload', {
                    method: 'POST',
                    body: fd,
                });
                if (!upRes.ok) {
                    var errText = await upRes.text();
                    throw new Error('Upload failed: ' + errText.slice(0, 120));
                }
                var up = await upRes.json();
            
                if (!up.url) throw new Error('Upload succeeded but no URL returned');
            
                urlInput.value = up.url;
                showPreview(up.url);
                setStatus('Uploaded to ' + folder + '/' + fileName
                    + '. URL saved when you click Save.');
            } catch (err) {
                console.error(err);
                setStatus(err.message || 'Upload failed', true);
            } finally {
                uploadBtn.disabled = false;
                fileInput.value = '';
            }
        });
    })();

    // ── Confirm modal ────────────────────────────────────────────
    // Any form with data-confirm="..." shows a themed modal
    // before submitting. Replaces native window.confirm().
    (function () {
        var modal = document.getElementById('confirm-modal');
        if (!modal) return;

        var messageEl   = modal.querySelector('#confirm-message');
        var okBtn       = modal.querySelector('[data-confirm-ok]');
        var pendingForm = null;
        var lastFocus   = null;

        function open(form) {
            pendingForm = form;
            messageEl.textContent = form.dataset.confirm || 'Are you sure?';
            lastFocus = document.activeElement;
            modal.hidden = false;
            okBtn.focus();
        }

        function close() {
            modal.hidden = true;
            pendingForm = null;
            if (lastFocus && lastFocus.focus) lastFocus.focus();
        }

        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!(form instanceof HTMLFormElement)) return;
            if (!form.dataset.confirm) return;
            if (form.dataset.confirmed === '1') return;
            e.preventDefault();
            open(form);
        });

        okBtn.addEventListener('click', function () {
            if (!pendingForm) return close();
            pendingForm.dataset.confirmed = '1';
            pendingForm.submit();
        });

        modal.querySelectorAll('[data-confirm-cancel]').forEach(function (el) {
            el.addEventListener('click', close);
        });

        document.addEventListener('keydown', function (e) {
            if (!modal.hidden && e.key === 'Escape') close();
        });
    })();

    // ── Emoji picker ─────────────────────────────────────────────
    // Curated set — no external library. Click the trigger
    // button to open, click a cell to insert, click outside
    // or press Escape to close.
    (function () {
        var input   = document.getElementById('emoji-input');
        var trigger = document.getElementById('emoji-trigger');
        var picker  = document.getElementById('emoji-picker');
        if (!input || !trigger || !picker) return;

        var groups = {
            'love':     ['❤️','💖','💗','💕','💞','💓','💘','💝','💟','🩷','💌','💋','😘','🥰','😍','🤍','🖤','💜','💙','💚','💛','🧡'],
            'feelings': ['🥹','🥺','😊','😄','🥲','😢','😭','😔','😞','😡','😤','🙁','🤗','🫂','🙏','🫶','😴','🥱','😪'],
            'cute':     ['🐻','🐰','🐱','🐶','🦊','🐹','🐼','🐨','🐸','🐣','🦋','🌸','🌷','🌹','🌻','🌼','💐','🍓','🍰','🧸'],
            'cosmic':   ['🌙','⭐','✨','🌟','💫','🌠','☀️','🌈','⛅','🌤️','🪐','🌌'],
            'moments':  ['🌅','🌄','🍵','☕','🎂','🎁','🎉','🎈','📸','🎵','🎶','📚','🍽️','🍕','🍦','🥂'],
            'symbols':  ['♡','♥','❀','✿','✦','✧','∞','☾','☽','♪','♫','❣️','💯'],
        };

        function render() {
            var html = '';
            Object.keys(groups).forEach(function (name) {
                html += '<div class="emoji-group">';
                html += '<div class="emoji-group-title">' + name + '</div>';
                html += '<div class="emoji-group-grid">';
                groups[name].forEach(function (ch) {
                    html += '<button type="button" class="emoji-cell" data-emoji="' + ch + '">' + ch + '</button>';
                });
                html += '</div></div>';
            });
            picker.innerHTML = html;
        }

        function open()  { picker.hidden = false; }
        function close() { picker.hidden = true; }

        trigger.addEventListener('click', function (e) {
            e.stopPropagation();
            picker.hidden ? open() : close();
        });

        picker.addEventListener('click', function (e) {
            var btn = e.target.closest('.emoji-cell');
            if (!btn) return;
            input.value = btn.dataset.emoji;
            close();
            input.focus();
        });

        document.addEventListener('click', function (e) {
            if (picker.hidden) return;
            if (picker.contains(e.target)) return;
            if (trigger.contains(e.target)) return;
            close();
        });

        document.addEventListener('keydown', function (e) {
            if (!picker.hidden && e.key === 'Escape') close();
        });

        render();
    })();

    // ── Category combobox (admin jar editor) ─────────────────────
    // Input + dropdown of existing categories. Selecting fills the
    // input (where it stays editable — e.g. pick "Memories 2026" and
    // edit the year), free text is allowed, and the server creates or
    // reuses the category automatically on save.
    (function () {
        var input  = document.getElementById('category-input');
        var menu   = document.getElementById('category-menu');
        var toggle = document.getElementById('category-toggle');
        var combo  = document.getElementById('category-combo');
        if (!input || !menu || !toggle || !combo) return;

        var items = [].slice.call(menu.querySelectorAll('.combo-item'));

        function open() {
            filter('');
            menu.hidden = false;
            input.setAttribute('aria-expanded', 'true');
        }
        function close() {
            menu.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            setActive(null);
        }
        function isOpen() { return !menu.hidden; }

        // Show every category, or only those matching the typed text.
        function filter(q) {
            q = (q || '').trim().toLowerCase();
            items.forEach(function (item) {
                var v = (item.dataset.value || '').toLowerCase();
                item.hidden = !!q && v.indexOf(q) === -1;
            });
            setActive(null);
        }

        var activeIdx = -1;
        function visibleItems() {
            return items.filter(function (item) { return !item.hidden; });
        }
        function setActive(idx) {
            items.forEach(function (item) { item.classList.remove('combo-active'); });
            activeIdx = idx;
            if (idx === null || idx < 0) return;
            var list = visibleItems();
            var item = list[idx];
            if (item) item.classList.add('combo-active');
        }
        function pick(item) {
            input.value = item.dataset.value || '';
            close();
            input.focus();
        }

        toggle.addEventListener('click', function () {
            isOpen() ? close() : open();
        });

        input.addEventListener('focus', function () { open(); });
        input.addEventListener('input', function () {
            if (!isOpen()) open(); else filter(input.value);
        });

        menu.addEventListener('pointerdown', function (e) {
            var item = e.target.closest('.combo-item');
            if (!item || item.hidden) return;
            e.preventDefault(); // keep focus on the input (no blur-close race)
            pick(item);
        });

        input.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && isOpen()) {
                close();
                return;
            }
            if (!isOpen()) return;
            var list = visibleItems();
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                if (!list.length) return;
                var delta = e.key === 'ArrowDown' ? 1 : -1;
                var next = (activeIdx < 0
                    ? (delta === 1 ? 0 : list.length - 1)
                    : (activeIdx + delta + list.length) % list.length);
                setActive(next);
                return;
            }
            if (e.key === 'Enter' && activeIdx !== null && activeIdx >= 0) {
                e.preventDefault(); // select instead of submitting the form
                var item = list[activeIdx];
                if (item) pick(item);
            }
        });

        document.addEventListener('pointerdown', function (e) {
            if (isOpen() && !combo.contains(e.target)) close();
        });
    })();

    // ── Drag-and-drop sorting (admin jars page) ──────────────────
    // Pointer-based, dependency-free live sorting:
    //   - drag a row handle  → reorder jars within their category
    //   - drag a group handle → reorder whole categories
    // The new order is auto-saved to /admin/jar-reorder.php as a flat
    // id list (categories in DOM order, jars within each in order).
    // Uncategorized stays pinned last and cannot be dragged.
    (function () {
        var root = document.getElementById('jars-admin');
        if (!root || root.dataset.dndWired) return;
        root.dataset.dndWired = '1';

        var csrf     = root.dataset.csrf || '';
        var statusEl = document.getElementById('save-status');
        var drag     = null;   // { row, group, moved, active, x, y }
        var saveTimer = null;

        function setStatus(text, kind) {
            if (!statusEl) return;
            statusEl.textContent = text;
            statusEl.className = 'save-status' + (kind ? ' ' + kind : '');
            statusEl.hidden = false;
        }
        function flashSaved() {
            setStatus('Saved ✓', 'ok');
            clearTimeout(saveTimer);
            saveTimer = setTimeout(function () { statusEl.hidden = true; }, 1600);
        }

        function activate() {
            if (drag.active) return;
            drag.active = true;
            var el = drag.row || drag.group;
            if (el) {
                el.classList.add('is-dragging');
                // Let hit-testing see through the dragged element —
                // otherwise it shuffles under the cursor and blocks
                // its own path the moment it crosses a neighbour.
                el.style.pointerEvents = 'none';
            }
            document.body.classList.add('is-drag-sorting');
        }
        function deactivate() {
            var el = drag && (drag.row || drag.group);
            if (el) {
                el.classList.remove('is-dragging');
                el.style.pointerEvents = '';
            }
            document.body.classList.remove('is-drag-sorting');
        }

        root.addEventListener('pointerdown', function (e) {
            if (drag) return;
            var handle = e.target.closest('.drag-handle');
            if (!handle) return;
            if (e.pointerType === 'mouse' && e.button !== 0) return;

            var row   = handle.closest('tr[data-jar-id]');
            var group = handle.closest('.jar-group');
            if (!group) return;
            // Pinned Uncategorized: its jars can drag, the header cannot.
            if (!row && group.classList.contains('jar-group-pinned')) return;
            drag = { row: row, group: group, moved: false, active: false,
                     x: e.clientX, y: e.clientY };
            e.preventDefault(); // no text selection while dragging
        });

        document.addEventListener('pointermove', function (e) {
            if (!drag) return;
            if (!drag.active) {
                if (Math.abs(e.clientX - drag.x) < 4 &&
                    Math.abs(e.clientY - drag.y) < 4) return;
                activate();
            }
            e.preventDefault();

            // Auto-scroll when nearing the viewport edge so long lists drag.
            if (e.clientY < 80) {
                window.scrollBy(0, -14);
            } else if (e.clientY > window.innerHeight - 80) {
                window.scrollBy(0, 14);
            }

            if (drag.row) {
                // Reorder the dragged row by geometry, not hit-testing:
                // hit-testing stalls because the dragged row ends up
                // under the cursor and blocks its own path. Walk the
                // page top-down and find the last boundary line the
                // cursor has crossed — a row's midpoint or a category
                // header's line. Rows in other categories count, so
                // crossing a category edge moves the jar there; landing
                // just under a header puts the jar first in it.
                var y = e.clientY;
                var anchor = null;          // element to drop after
                var beforeEl = null;        // …or element to drop before
                var groupEls = root.querySelectorAll('.jar-group');
                for (var i = 0; i < groupEls.length; i++) {
                    var gEl = groupEls[i];
                    var head = gEl.querySelector('.jar-group-header');
                    if (head.getBoundingClientRect().top + 10 <= y) {
                        anchor = null;
                        beforeEl = null;
                    }
                    var rowsG = gEl.querySelectorAll('tr[data-jar-id]');
                    for (var r = 0; r < rowsG.length; r++) {
                        var rowG = rowsG[r];
                        if (rowG === drag.row) continue;
                        var box = rowG.getBoundingClientRect();
                        if (box.top + box.height / 2 <= y) {
                            anchor = rowG;
                            beforeEl = null;
                        } else {
                            if (!anchor && !beforeEl) beforeEl = rowG;
                            break;
                        }
                    }
                }
                if (!anchor && !beforeEl) return;
                if (anchor === drag.row.previousElementSibling) return; // no-op
                if (beforeEl === drag.row || beforeEl === drag.row.nextSibling) return; // no-op
                if (anchor) {
                    anchor.parentElement.insertBefore(
                        drag.row, anchor.nextSibling);
                } else {
                    beforeEl.parentElement.insertBefore(drag.row, beforeEl);
                }
                drag.moved = true;
            } else {
                // Reorder whole category sections by the same geometry
                // rule, using each group's header line. The pinned
                // Uncategorized group can never be crossed.
                var yG = e.clientY;
                var groups = root.querySelectorAll('.jar-group');
                var anchorG = null;
                for (var k = 0; k < groups.length; k++) {
                    if (groups[k] === drag.group) continue;
                    var header = groups[k].querySelector('.jar-group-header');
                    var midG = header.getBoundingClientRect().top + 10;
                    if (midG <= yG) anchorG = groups[k];
                    else break;
                }
                if (!anchorG) {
                    for (var m = 0; m < groups.length; m++) {
                        if (groups[m] !== drag.group) { anchorG = groups[m]; break; }
                    }
                    if (!anchorG) return;
                    if (anchorG === drag.group.nextElementSibling) return;
                    anchorG.parentElement.insertBefore(drag.group, anchorG);
                } else if (anchorG.classList.contains('jar-group-pinned')) {
                    // Never below the pinned Uncategorized group.
                    if (anchorG === drag.group.nextElementSibling) return;
                    anchorG.parentElement.insertBefore(drag.group, anchorG);
                } else {
                    if (anchorG === drag.group.previousElementSibling) return;
                    anchorG.parentElement.insertBefore(
                        drag.group, anchorG.nextSibling);
                }
                drag.moved = true;
            }
        });

        function collectGroups() {
            var groups = [];
            root.querySelectorAll('.jar-group').forEach(function (group) {
                var ids = [];
                group.querySelectorAll('tr[data-jar-id]').forEach(function (tr) {
                    ids.push(parseInt(tr.dataset.jarId, 10));
                });
                groups.push({
                    category: group.dataset.category || '',
                    ids: ids,
                });
            });
            return groups;
        }

        function save() {
            setStatus('Saving…');
            fetch('/admin/jar-reorder.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrf,
                },
                body: JSON.stringify({ groups: collectGroups() }),
            }).then(function (res) {
                if (!res.ok) throw new Error('HTTP ' + res.status);
                return res.json();
            }).then(function (data) {
                if (data && data.ok) { flashSaved(); return; }
                throw new Error((data && data.error) || 'Save failed');
            }).catch(function () {
                setStatus('Save failed — reloading…', 'err');
                setTimeout(function () { window.location.reload(); }, 1200);
            });
        }

        document.addEventListener('pointerup', function () {
            if (!drag) return;
            var moved = drag.moved;
            deactivate();
            drag = null;
            if (moved) save();
        });
        document.addEventListener('pointercancel', function () {
            if (!drag) return;
            deactivate();
            drag = null;
        });
    })();

    // ── Jar page draw logic ──────────────────────────────────────
    const page = document.querySelector('.jar-page');
    if (!page) return;

    const jarId    = page.dataset.jarId;
    const csrf     = page.dataset.csrf;
    const stage    = document.getElementById('jar-stage');
    const jarBtn   = document.getElementById('jar-btn');
    const slot     = document.getElementById('msg-slot');
    const drawBtn  = document.getElementById('draw-btn');
    const actions  = document.getElementById('jar-actions');
    if (!jarId || !stage || !jarBtn || !slot || !drawBtn || !actions) return;

    const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const OPEN_MS   = reduceMotion ? 0 : 600;
    const PRE_DELAY = reduceMotion ? 0 : 180;

    let drawing   = false;
    let firstDraw = true;

    function showJar() {
        stage.hidden = false;
        stage.classList.remove('is-shaking', 'is-opening');
        slot.hidden = true;
        slot.innerHTML = '';
    }

    function hideJar() {
        stage.hidden = true;
        stage.classList.remove('is-shaking', 'is-opening');
    }

    function shake() {
        if (reduceMotion) return;
        stage.classList.remove('is-shaking');
        void stage.offsetWidth;
        stage.classList.add('is-shaking');
    }

    function openJar() {
        if (reduceMotion) return Promise.resolve();
        stage.classList.add('is-opening');
        return new Promise((resolve) => setTimeout(resolve, OPEN_MS));
    }

    async function draw() {
        if (drawing) return;
        drawing = true;

        jarBtn.disabled  = true;
        drawBtn.disabled = true;

        if (stage.hidden) {
            showJar();
            await new Promise(requestAnimationFrame);
        }

        shake();
        await new Promise((r) => setTimeout(r, PRE_DELAY));

        const openPromise = openJar();

        const reqPromise = (async () => {
            const body = new URLSearchParams();
            body.set('jar_id', jarId);
            body.set('_csrf', csrf);

            const res = await fetch('/jar-draw.php', {
                method: 'POST',
                headers: { 'X-CSRF-Token': csrf },
                body,
                credentials: 'same-origin',
            });

            if (res.status === 401) {
                window.location.href = '/login.php';
                throw new Error('unauthenticated');
            }
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        })();

        try {
            const [data] = await Promise.all([reqPromise, openPromise]);

            if (!data.ok) {
                slot.innerHTML = '<article class="msg-card">'
                    + '<p class="muted" style="text-align:center;">'
                    + 'Something went wrong. Please try again.</p></article>';
            } else if (data.empty) {
                slot.innerHTML = '<article class="msg-card msg-empty"><p>'
                    + escapeHtml(data.message) + '</p></article>';
            } else {
                slot.innerHTML = data.html;
            }

            hideJar();
            slot.hidden = false;

            if (!reduceMotion) {
                slot.classList.remove('is-revealed');
                void slot.offsetWidth;
                slot.classList.add('is-revealed');
            }

            if (firstDraw) {
                actions.hidden = false;
                firstDraw = false;
            }
            drawBtn.disabled = false;
        } catch (err) {
            console.error(err);
            showJar();
            drawBtn.disabled = false;
            jarBtn.disabled  = false;
        } finally {
            drawing = false;
            jarBtn.disabled = false;
        }
    }

    function escapeHtml(s) {
        return String(s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    jarBtn.addEventListener('click', draw);
    drawBtn.addEventListener('click', draw);
})();