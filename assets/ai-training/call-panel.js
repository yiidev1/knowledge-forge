/**
 * AI Order Training — Start Training with the floating AI Customer panel.
 *
 * One press of Start Training on the listing:
 *   1. asks for a Document Picture-in-Picture window (the floating panel) and a compact popup window for the
 *      Practice Order (practiceWindow), BOTH inside the click — the panel first, because window.open()
 *      consumes the user's gesture (see order-testing.js);
 *   2. creates or resumes the training session (the existing train action, answered as JSON);
 *   3. opens the Practice Order for it (the existing practice action) and points that window at it;
 *   4. furnishes the panel: the AI Customer call, the order and training status, Finish and Cancel;
 *   5. connects the call at once when this training's call has never started (the press IS the intent to
 *      call — no separate Start Call). A training that already had a call offers Call Again instead, and
 *      nothing else (a reload, the panel reopened, a result opened) ever starts a paid call by itself.
 *
 * The call itself is the session page's call (WebRTC to OpenAI Realtime through this server; no credential
 * reaches the page), driven from this tab and drawn in the floating window, which stays on top while the
 * trainee works in the Order58 tab. A training whose AI provider is Google Gemini reaches Gemini Live over a
 * WebSocket instead (AotVoice.gemini in voice.js, with a short-lived token from this server); its messages
 * arrive as the same events, so everything below is shared. The server decides the provider (the attempt's own). When the panel is not available (no secure context, an older browser,
 * the window refused) the press falls back to the normal form post and the existing session page.
 *
 * Completion: while the panel is open the page asks the server every 10 s (for at most 15 minutes)
 * whether a demo-order file for this original order has arrived — a local file-name check, no import and
 * no Order58 call. A NEW file triggers the existing Finish once (import, match to THIS practice, score).
 * If it scores while the customer is still on the line, the customer says one short goodbye and hangs up.
 * The training never completes on anything but that existing match. Once the result is saved (and any call
 * is over) the listing tab opens the result: at once when it is the tab in front, otherwise the moment the
 * trainee comes back to it — and the panel's View Result brings that tab forward (a press in the panel is a
 * gesture; without one the browser does not let a page bring its own tab to the front).
 *
 * Every value is written with textContent; every address comes from the server.
 */
(function () {
    'use strict';

    var FORM = 'form[data-aot-train]';
    var POLL_MS = 10000;
    var POLL_LIMIT_MS = 15 * 60 * 1000;
    // The employee answers the phone first; if nobody speaks this long after the line opens, the customer says "Hello?".
    var HELLO_MS = 6000;

    /*
     * The employee asking the customer to hold on ("one moment", "give me a second", "let me find it", "I'm typing
     * it in"): data entry takes time, so the silence before "are you still there?" grows to the server's
     * silenceWaitSeconds (2026-12-10). Read from the employee's own words as they are transcribed; their next words
     * decide again. Nothing else depends on it — no reply is triggered or held back by it.
     */
    var HOLD_ON = /\b(?:one|a|just a|give me a|gimme a) (?:moment|sec|second|minute|min)\b|\b(?:hold|hang) on\b|\bplease hold\b|\bhold please\b|\bbear with me\b|\blet me (?:check|find|see|look|search|get|enter|type|put|pull)\b|\b(?:i'?m|i am) (?:typing|entering|putting|looking|searching|checking)\b/i;
    function holdOn(text) { return HOLD_ON.test(String(text || '')); }
    var panel = null;
    /*
     * The Practice Order tab opened for each order, while this listing page lives: Resume Training and the
     * panel's Open Practice Order bring THAT tab back instead of opening a second one (and never reload it,
     * which would wipe the order being entered). Only the window reference survives — the browser keeps
     * `closed` and `focus()` usable across origins — so after a reload of the listing it is gone: a later
     * resume opens a fresh tab. Finding a tab by name instead would need the Order58 page to keep a link
     * back to this page (`opener`), which this module deliberately cuts.
     */
    var practiceTabs = {};

    /*
     * The Practice Order opens in a compact popup window of its own (2026-12-09) rather than a full tab, so the
     * Order58 form, the floating AI Customer panel (always on top) and this listing can share one screen. It is a
     * normal top-level window of the same browser profile — Order58's own sign-in, cookies and form posts work
     * exactly as in a tab (an iframe could not: Order58's cookies are refused inside another site's frame). Sized
     * from the screen and kept clear of the right-hand side, where Chrome puts the floating panel; it can be
     * moved and resized. A browser may ignore size and position, or open a tab instead — the training works
     * the same either way, and a blocked window leaves the panel's Open Practice Order button (a fresh press).
     */
    function practiceWindow(from, url) {
        var s = from.screen || window.screen;
        var availWidth = s.availWidth || 1280;
        var availHeight = s.availHeight || 800;
        var left = typeof s.availLeft === 'number' ? s.availLeft : 0;
        var top = typeof s.availTop === 'number' ? s.availTop : 0;
        var width = Math.max(760, Math.min(1280, availWidth - 400));
        var height = Math.max(560, Math.min(availHeight - 60, 960));
        return from.open(url, '_blank', 'popup=yes,width=' + width + ',height=' + height + ',left=' + (left + 16) + ',top=' + (top + 16));
    }

    /*
     * The floating panel needs a GENUINELY secure page: https, or this computer's own loopback address
     * (localhost, *.localhost, 127.x.x.x). A page that is "secure" only because of Chrome's flag "Insecure
     * origins treated as secure" (for example http://knowledge-forge.local) reports isSecureContext, but
     * Chrome never finishes opening the floating window there — reproduced in Chrome 143: the request stalls
     * the page and no panel appears while the Practice Order tab still opens. Such a page goes to the
     * existing training page instead, and says why.
     */
    function genuinelySecure() {
        var h = window.location.hostname;
        return window.location.protocol === 'https:'
            || h === 'localhost' || /\.localhost$/.test(h)
            || /^127(?:\.\d{1,3}){3}$/.test(h) || h === '[::1]';
    }

    // Why the panel was not used, for the training page to explain (same tab, read once there).
    var FALLBACK_KEY = 'aot-panel-fallback';
    function fallbackReason(reason) {
        try { window.sessionStorage.setItem(FALLBACK_KEY, reason); } catch (e) { /* storage unavailable */ }
    }

    function supported() {
        return genuinelySecure()
            && window.isSecureContext === true
            && 'documentPictureInPicture' in window
            && typeof window.documentPictureInPicture.requestWindow === 'function'
            && typeof window.fetch === 'function'
            && typeof window.RTCPeerConnection === 'function'
            && !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia);
    }

    function csrf(form) {
        var f = (form || document).querySelector('input[name="_csrf"]');
        return f ? f.value : '';
    }

    function request(url, method, fields, token, keepalive) {
        var init = { method: method, credentials: 'same-origin', keepalive: !!keepalive, headers: { Accept: 'application/json', 'X-Requested-With': 'fetch' } };
        if (method === 'POST') {
            var body = new FormData();
            Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
            init.body = body;
            init.headers['X-CSRF-Token'] = token;
        }
        return window.fetch(url, init).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, status: r.status, data: d || {} }; });
        });
    }

    // A one-line note under a row's Training button that removes itself after a few seconds.
    function flash(form, text) {
        note(form, text);
        window.setTimeout(function () { note(form, ''); }, 5000);
    }

    function note(form, text) {
        var row = form.closest('tr');
        var el = row ? row.querySelector('[data-aot-train-note]') : null;
        if (!el && row) {
            el = document.createElement('span');
            el.className = 'aot-reason';
            el.setAttribute('data-aot-train-note', '');
            form.parentNode.appendChild(el);
        }
        if (el) { el.textContent = text; }
    }

    /*
     * The microphone permission is settled in THIS tab before the panel opens, so the browser's prompt
     * appears where the trainee is looking (a prompt raised later from a background tab is easy to miss).
     * Once granted it is remembered, and every later press goes straight to the panel.
     */
    var micState = 'unknown';
    if (navigator.permissions && navigator.permissions.query) {
        navigator.permissions.query({ name: 'microphone' }).then(function (s) {
            micState = s.state;
            s.onchange = function () { micState = s.state; };
        }, function () { micState = 'unknown'; });
    }

    document.addEventListener('submit', function (event) {
        var form = event.target && event.target.closest ? event.target.closest(FORM) : null;
        if (!form) {
            return;
        }
        // Not possible here, or the microphone is blocked: the normal form post — the existing session
        // page, which says why the floating panel was not used and how to allow the microphone.
        if (!supported()) {
            fallbackReason(genuinelySecure() ? 'unsupported' : 'insecure');
            return;
        }
        if (micState === 'denied') {
            fallbackReason('microphone');
            return;
        }
        event.preventDefault();
        if (panel) {
            // The floating panel is open: Resume Training on its own order shows it again; another order is
            // refused with a short note that clears itself (the row stays compact).
            if (panel.form !== form) { flash(form, 'Finish or cancel the open training first.'); }
            focusPanel();
            return;
        }
        if (micState !== 'granted') {
            navigator.mediaDevices.getUserMedia({ audio: true }).then(function (s) {
                s.getTracks().forEach(function (t) { t.stop(); });
                micState = 'granted';
                note(form, 'Microphone allowed. Press Start Training again to open the call.');
            }, function (err) {
                var refused = !!(err && err.name === 'NotAllowedError');
                if (refused) {
                    micState = 'denied';
                }
                // Not allowed, or no usable microphone: the existing session page, which says what to do.
                fallbackReason(refused ? 'microphone' : 'no-microphone');
                form.submit();
            });
            return;
        }
        open(form);
    });

    function open(form) {
        var button = form.querySelector('button');
        // FIRST the panel, THEN the tab — both inside the click (see the note at the top).
        // A window that never appears (no display, a browser that ignores the request) must not leave the
        // trainee waiting: after a few seconds the existing session page takes over in this tab.
        var asked = window.documentPictureInPicture.requestWindow({ width: 320, height: 360 });
        var pipPromise = Promise.race([asked, new Promise(function (resolve, reject) { window.setTimeout(function () { reject(new Error('timeout')); }, 4000); })]);
        asked.then(function (pip) { if (panel === null || panel.pipFailed) { try { pip.close(); } catch (e) { /* closed */ } } }, function () { /* refused */ });
        var known = practiceTabs[form.action];
        var reused = !!(known && !known.closed);
        var tab = reused ? known : practiceWindow(window, 'about:blank');
        if (tab && !reused) { try { tab.opener = null; } catch (e) { /* read-only */ } practiceTabs[form.action] = tab; }
        if (button) { button.disabled = true; }
        note(form, '');

        panel = { form: form, tab: tab, reusedTab: reused, pip: null, seen: {}, phase: 'preparing', training: 'IN_PROGRESS', finishing: false };
        var me = panel;

        pipPromise.then(function (pip) {
            if (panel !== me) { pip.close(); return; }
            // A window the screen does not show is no panel: the training page takes over.
            if (!(pip.innerWidth > 0 && pip.innerHeight > 0)) {
                me.pipFailed = true;
                try { pip.close(); } catch (e) { /* closed */ }
                return;
            }
            me.pip = pip;
            furnish(me);
        }, function () {
            me.pipFailed = true;
        });

        request(form.action, 'POST', { _csrf: csrf(form) }, csrf(form)).then(function (r) {
            if (button) { button.disabled = false; }
            if (!r.ok || !r.data.attemptId || !r.data.urls) {
                fail(me, (r.data && r.data.error) || 'The training could not be started. Try again.');
                return;
            }
            me.session = r.data;
            // A resumed session that already had calls offers "Call Again" — never claims a call is live.
            me.called = (r.data.calls || 0) > 0;
            rowState(me, r.data.stage || 'READY');
            me.token = r.data.csrf || csrf(form);
            var fallback = function () {
                // No panel after all: the existing session page, in this tab, exactly as before.
                fallbackReason('window');
                me.pipFailed = true;
                if (tab) { try { tab.close(); } catch (e) { /* closed */ } }
                panel = null;
                window.location.assign(me.session.urls.page);
            };
            return pipPromise.then(function () {
                if (me.pipFailed || !me.pip) { fallback(); return null; }
                render(me);
                // The press of Start Training is the intent to call: a training whose call never started connects
                // now (no separate Start Call). One that already had a call waits for Call Again.
                if (!me.called) { startCall(me); }
                return openPractice(me);
            }, fallback);
        }).catch(function () {
            if (button) { button.disabled = false; }
            fail(me, 'Knowledge Forge could not be reached. Check the connection and try again.');
        });
    }

    function fail(me, message) {
        if (me.tab) { try { me.tab.close(); } catch (e) { /* closed */ } }
        if (me.pip) { try { me.pip.close(); } catch (e) { /* closed */ } }
        if (panel === me) { panel = null; }
        note(me.form, message);
    }

    function openPractice(me) {
        return request(me.session.urls.practice, 'POST', {}, me.token).then(function (r) {
            var url = r.data.url;
            if (!r.ok || typeof url !== 'string' || url.indexOf('https://') !== 0) {
                if (me.tab) { try { me.tab.close(); } catch (e) { /* closed */ } }
                me.tab = null;
                say(me, 'error', r.data.error || 'The Practice Order could not be opened. Use ⋯ → Open Practice Order to try again.');
                return;
            }
            me.practiceUrl = url;
            if (me.tab && !me.tab.closed && me.reusedTab) {
                // The trainee's Practice Order tab is still open: bring it forward, never reload it.
                try { me.tab.focus(); } catch (e) { /* the browser may refuse */ }
            } else if (me.tab && !me.tab.closed) {
                me.tab.location.replace(url);
            } else {
                // The browser blocked the tab: ONE clear action in the panel (a press there is a new gesture).
                show(me, 'blocked', true);
            }
            startPolling(me);
        });
    }

    /* ---- the panel ---------------------------------------------------------------------------------- */

    function el(doc, tag, cls, text) {
        var e = doc.createElement(tag);
        if (cls) { e.className = cls; }
        if (text !== undefined) { e.textContent = text; }
        return e;
    }

    function furnish(me) {
        var doc = me.pip.document;
        var sheets = document.querySelectorAll('link[rel="stylesheet"]');
        for (var i = 0; i < sheets.length; i++) { doc.head.appendChild(sheets[i].cloneNode(true)); }
        doc.title = 'AI Customer';
        doc.body.className = 'aot-pip';
        doc.body.appendChild(el(doc, 'p', 'aot-pip__preparing', 'Preparing your training…'));
        me.pip.addEventListener('pagehide', function () { closed(me); });
    }

    /* SVG icons (built as DOM nodes — no markup strings, no inline styles). Lucide-style 24×24 strokes. */
    var ICONS = {
        phone: [['path', 'M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z']],
        hangup: [['path', 'M22 16.92v3a2 2 0 0 1-2.18 2 19.79 19.79 0 0 1-8.63-3.07 19.5 19.5 0 0 1-6-6 19.79 19.79 0 0 1-3.07-8.67A2 2 0 0 1 4.11 2h3a2 2 0 0 1 2 1.72c.13.96.36 1.9.7 2.81a2 2 0 0 1-.45 2.11L8.09 9.91a16 16 0 0 0 6 6l1.27-1.27a2 2 0 0 1 2.11-.45c.91.34 1.85.57 2.81.7A2 2 0 0 1 22 16.92z', 'rotate(135 12 12)']],
        mic: [['path', 'M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z'], ['path', 'M19 10v2a7 7 0 0 1-14 0v-2'], ['path', 'M12 19v3']],
        micOff: [['path', 'M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3z'], ['path', 'M19 10v2a7 7 0 0 1-14 0v-2'], ['path', 'M12 19v3'], ['path', 'M3 3l18 18']],
        volume: [['path', 'M11 5 6 9H2v6h4l5 4V5z'], ['path', 'M15.54 8.46a5 5 0 0 1 0 7.07'], ['path', 'M19.07 4.93a10 10 0 0 1 0 14.14']],
        more: [['path', 'M5 12h.01'], ['path', 'M12 12h.01'], ['path', 'M19 12h.01']],
        minimize: [['path', 'M5 12h14']],
        restore: [['path', 'M5 5h14v14H5z']],
        flag: [['path', 'M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z'], ['path', 'M4 22v-7']],
        external: [['path', 'M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6'], ['path', 'M15 3h6v6'], ['path', 'M10 14 21 3']],
        chat: [['path', 'M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z']],
        close: [['path', 'M18 6 6 18'], ['path', 'M6 6l12 12']],
    };

    function icon(doc, name) {
        var NS = 'http://www.w3.org/2000/svg';
        var svg = doc.createElementNS(NS, 'svg');
        svg.setAttribute('viewBox', '0 0 24 24');
        svg.setAttribute('width', '18');
        svg.setAttribute('height', '18');
        svg.setAttribute('fill', 'none');
        svg.setAttribute('stroke', 'currentColor');
        svg.setAttribute('stroke-width', '2');
        svg.setAttribute('stroke-linecap', 'round');
        svg.setAttribute('stroke-linejoin', 'round');
        svg.setAttribute('aria-hidden', 'true');
        svg.setAttribute('class', 'aot-pip__icon-svg');
        (ICONS[name] || []).forEach(function (d) {
            var path = doc.createElementNS(NS, d[0]);
            path.setAttribute('d', d[1]);
            if (d[2]) { path.setAttribute('transform', d[2]); }
            svg.appendChild(path);
        });
        return svg;
    }

    // A button with an icon and (optionally) a visible label; the label is what assistive tech reads.
    function iconButton(doc, cls, iconName, label, visibleLabel) {
        var b = el(doc, 'button', cls);
        b.type = 'button';
        b.appendChild(icon(doc, iconName));
        if (visibleLabel) {
            b.appendChild(el(doc, 'span', 'aot-pip__label', label));
        } else {
            b.setAttribute('aria-label', label);
            b.title = label;
        }
        return b;
    }

    function setIcon(me, button, iconName) {
        var old = button.querySelector('svg');
        var fresh = icon(me.pip.document, iconName);
        if (old) { button.replaceChild(fresh, old); } else { button.insertBefore(fresh, button.firstChild); }
    }

    /*
     * The panel: a compact voice-call surface. Only what a caller needs is on screen — the AI customer's
     * orb, ONE status line driven by the voice engine's own events, the call controls and Finish Training.
     * Everything else (conversation, Practice Order, Cancel Training, which order this is) sits in the ⋯ menu.
     */
    function render(me) {
        var doc = me.pip.document;
        var s = me.session;
        doc.body.textContent = '';
        var root = el(doc, 'section', 'aot-pip__panel');
        root.setAttribute('data-mode', '');
        root.setAttribute('data-phase', 'idle');
        me.root = root;
        me.ui = {};

        var head = el(doc, 'header', 'aot-pip__head');
        head.appendChild(el(doc, 'strong', 'aot-pip__title', 'AI Customer'));
        me.ui.menuBtn = iconButton(doc, 'aot-pip__hbtn', 'more', 'More options');
        me.ui.menuBtn.setAttribute('aria-expanded', 'false');
        me.ui.min = iconButton(doc, 'aot-pip__hbtn', 'minimize', 'Collapse');
        head.appendChild(me.ui.menuBtn);
        head.appendChild(me.ui.min);
        root.appendChild(head);

        // The ⋯ menu: secondary actions, closed by default.
        me.ui.menu = el(doc, 'div', 'aot-pip__menu');
        me.ui.menu.hidden = true;
        me.ui.menu.setAttribute('role', 'menu');
        me.ui.menu.appendChild(el(doc, 'p', 'aot-pip__menu-caption', [s.storeName, 'Order #' + s.orderNumber, s.orderTypeLabel].filter(Boolean).join(' · ')));
        me.ui.toggle = iconButton(doc, 'aot-pip__menu-item', 'chat', 'Show conversation', true);
        me.ui.practiceMenu = iconButton(doc, 'aot-pip__menu-item', 'external', 'Open Practice Order', true);
        me.ui.cancel = iconButton(doc, 'aot-pip__menu-item aot-pip__menu-item--danger', 'close', 'Cancel Training', true);
        [me.ui.toggle, me.ui.practiceMenu, me.ui.cancel].forEach(function (b) { b.setAttribute('role', 'menuitem'); me.ui.menu.appendChild(b); });
        root.appendChild(me.ui.menu);

        var stage = el(doc, 'div', 'aot-pip__stage');
        me.ui.orb = el(doc, 'canvas', 'aot-pip__orb');
        me.ui.orb.setAttribute('aria-hidden', 'true');
        stage.appendChild(me.ui.orb);
        me.ui.state = el(doc, 'p', 'aot-pip__state', me.called ? 'Call ended' : 'Connecting…');
        me.ui.state.setAttribute('role', 'status');
        me.ui.state.setAttribute('aria-live', 'polite');
        stage.appendChild(me.ui.state);
        me.ui.timer = el(doc, 'p', 'aot-pip__timer', '00:00');
        me.ui.timer.hidden = true;
        stage.appendChild(me.ui.timer);
        // Training call recording: the trainee is told, for the whole call, that this call is being recorded.
        me.ui.recNotice = el(doc, 'p', 'aot-rec-notice', 'This call is recorded for training review');
        me.ui.recNotice.hidden = true;
        stage.appendChild(me.ui.recNotice);
        // One compact line for what the trainee must know (an error, or why the training is not done yet).
        me.ui.info = el(doc, 'p', 'aot-pip__note');
        me.ui.info.hidden = true;
        me.ui.error = el(doc, 'p', 'aot-pip__note aot-pip__note--error');
        me.ui.error.hidden = true;
        me.ui.error.setAttribute('role', 'alert');
        stage.appendChild(me.ui.info);
        stage.appendChild(me.ui.error);
        // The browser blocked the Practice Order tab: ONE clear action to open it (a press here is a new gesture).
        me.ui.blocked = el(doc, 'div', 'aot-pip__blocked');
        me.ui.blocked.hidden = true;
        me.ui.blocked.appendChild(el(doc, 'p', '', 'The browser blocked the Practice Order tab.'));
        me.ui.practice = iconButton(doc, 'aot-pip__btn aot-pip__btn--ghost', 'external', 'Open Practice Order', true);
        me.ui.blocked.appendChild(me.ui.practice);
        me.ui.blocked.appendChild(el(doc, 'p', 'aot-pip__hint', 'Allow pop-ups for this site to open it automatically next time.'));
        stage.appendChild(me.ui.blocked);
        // Done: the score and View Results.
        me.ui.done = el(doc, 'div', 'aot-pip__done');
        me.ui.done.hidden = true;
        me.ui.score = el(doc, 'p', 'aot-pip__score');
        me.ui.results = el(doc, 'button', 'aot-pip__btn aot-pip__btn--primary', 'View Result');
        me.ui.results.type = 'button';
        me.ui.done.appendChild(me.ui.score);
        me.ui.done.appendChild(me.ui.results);
        stage.appendChild(me.ui.done);
        root.appendChild(stage);

        var controls = el(doc, 'div', 'aot-pip__controls');
        // Not part of the normal start (the call connects by itself): Call Again after a call, or Connect call
        // when connecting failed (microphone refused, connection lost) — one clear action, a press in the panel.
        me.ui.start = iconButton(doc, 'aot-pip__btn aot-pip__btn--primary aot-pip__start', 'phone', 'Connect call', true);
        me.ui.mute = iconButton(doc, 'aot-pip__round', 'mic', 'Mute microphone');
        me.ui.mute.disabled = true;
        me.ui.end = iconButton(doc, 'aot-pip__round aot-pip__round--end', 'hangup', 'End call');
        me.ui.end.disabled = true;
        me.ui.speaker = iconButton(doc, 'aot-pip__round', 'volume', 'Volume');
        me.ui.speaker.setAttribute('aria-expanded', 'false');
        controls.appendChild(me.ui.start);
        controls.appendChild(me.ui.mute);
        controls.appendChild(me.ui.end);
        controls.appendChild(me.ui.speaker);
        root.appendChild(controls);

        me.ui.volumeBox = el(doc, 'label', 'aot-pip__volume');
        me.ui.volumeBox.hidden = true;
        me.ui.volumeBox.appendChild(el(doc, 'span', 'aot-pip__sr', 'Volume'));
        me.ui.volume = el(doc, 'input');
        me.ui.volume.type = 'range';
        me.ui.volume.min = '0';
        me.ui.volume.max = '1';
        me.ui.volume.step = '0.05';
        me.ui.volume.value = '1';
        me.ui.volumeBox.appendChild(me.ui.volume);
        root.appendChild(me.ui.volumeBox);

        me.ui.finish = iconButton(doc, 'aot-pip__finish', 'flag', 'Finish Training', true);
        root.appendChild(me.ui.finish);

        me.ui.transcript = el(doc, 'ol', 'aot-call__transcript aot-pip__transcript');
        me.ui.transcript.hidden = true;
        root.appendChild(me.ui.transcript);
        doc.body.appendChild(root);

        var closeMenu = function () { me.ui.menu.hidden = true; me.ui.menuBtn.setAttribute('aria-expanded', 'false'); };
        me.ui.menuBtn.addEventListener('click', function () {
            var open = me.ui.menu.hidden;
            me.ui.menu.hidden = !open;
            me.ui.menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        doc.addEventListener('keydown', function (ev) { if (ev.key === 'Escape') { closeMenu(); me.ui.volumeBox.hidden = true; } });
        me.ui.start.addEventListener('click', function () { startCall(me); });
        me.ui.end.addEventListener('click', function () { hangUp(me, '', 'manual'); });
        me.ui.mute.addEventListener('click', function () { toggleMute(me); });
        me.ui.speaker.addEventListener('click', function () {
            var open = me.ui.volumeBox.hidden;
            me.ui.volumeBox.hidden = !open;
            me.ui.speaker.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        me.ui.volume.addEventListener('input', function () {
            if (me.audio) { me.audio.volume = Number(me.ui.volume.value); }
            setIcon(me, me.ui.speaker, 'volume');
            me.ui.speaker.classList.toggle('is-off', Number(me.ui.volume.value) === 0);
        });
        me.ui.toggle.addEventListener('click', function () {
            var show = me.ui.transcript.hidden;
            me.ui.transcript.hidden = !show;
            me.ui.toggle.querySelector('.aot-pip__label').textContent = show ? 'Hide conversation' : 'Show conversation';
            closeMenu();
            fit(me, show ? 560 : 360);
        });
        me.ui.min.addEventListener('click', function () {
            var compact = !root.classList.contains('is-compact');
            root.classList.toggle('is-compact', compact);
            setIcon(me, me.ui.min, compact ? 'restore' : 'minimize');
            me.ui.min.setAttribute('aria-label', compact ? 'Expand' : 'Collapse');
            me.ui.min.title = compact ? 'Expand' : 'Collapse';
            closeMenu();
            fit(me, compact ? 150 : (me.ui.transcript.hidden ? 360 : 560));
        });
        var openTab = function () {
            closeMenu();
            var open = practiceTabs[me.form.action];
            if (open && !open.closed) {
                // Already open: show that tab (a press here is a gesture), never a second copy.
                try { open.focus(); } catch (e) { /* the browser may refuse */ }
                show(me, 'blocked', false);
                return;
            }
            if (me.practiceUrl) {
                var t = practiceWindow(me.pip, me.practiceUrl);
                if (t) { try { t.opener = null; } catch (e) { /* read-only */ } practiceTabs[me.form.action] = t; show(me, 'blocked', false); }
                return;
            }
            me.ui.practice.disabled = true;
            me.tab = practiceWindow(me.pip, 'about:blank');
            if (me.tab) { try { me.tab.opener = null; } catch (e) { /* read-only */ } practiceTabs[me.form.action] = me.tab; }
            openPractice(me).then(function () { me.ui.practice.disabled = false; });
        };
        me.ui.practice.addEventListener('click', openTab);
        me.ui.practiceMenu.addEventListener('click', openTab);
        // Two-step confirmations in the panel itself (a native dialog in a small floating window is easy to
        // lose behind other windows): the first press asks, a second press within 5 s confirms.
        var confirmFirst = function (button, question, label) {
            var text = button.querySelector('.aot-pip__label') || button;
            if (button.getAttribute('data-confirm') === '1') { return true; }
            button.setAttribute('data-confirm', '1');
            text.textContent = question;
            me.pip.setTimeout(function () { button.removeAttribute('data-confirm'); text.textContent = label; }, 5000);
            return false;
        };
        me.ui.finish.addEventListener('click', function () {
            if (me.call && !confirmFirst(me.ui.finish, 'End call and finish?', 'Finish Training')) { return; }
            me.ui.finish.removeAttribute('data-confirm');
            me.ui.finish.querySelector('.aot-pip__label').textContent = 'Finish Training';
            finish(me, true);
        });
        me.ui.cancel.addEventListener('click', function () {
            if (!confirmFirst(me.ui.cancel, 'Press again to cancel', 'Cancel Training')) { return; }
            me.ui.cancel.removeAttribute('data-confirm');
            closeMenu();
            if (me.call) { hangUp(me, '', 'cancelled'); }
            stopPolling(me);
            request(s.urls.cancel, 'POST', {}, me.token).then(function () {
                me.training = 'CANCELLED';
                trainingStatus(me, 'Cancelled');
                rowState(me, 'CANCELLED');
                setDisabled(me, true);
                setState(me, 'Training cancelled', 'ended');
                say(me, 'info', 'You can close this panel.');
            });
        });
        me.ui.results.addEventListener('click', function () {
            if (!me.resultUrl) { return; }
            // A press in the panel is a gesture: the browser lets this listing tab come to the front.
            try { window.focus(); } catch (e) { /* the browser may refuse */ }
            window.location.assign(me.resultUrl);
        });

        buttons(me, 'idle');
        draw(me);
        window.__aotPanel = {
            startCall: function () { startCall(me); },
            endCall: function () { hangUp(me, '', 'manual'); },
            state: function () { return me.phase; },
            status: function () { return { call: me.root.getAttribute('data-call') || '', order: me.root.getAttribute('data-order') || '', training: me.root.getAttribute('data-training') || '', text: me.ui.state.textContent }; },
            training: function () { return me.training; },
            attempt: function () { return me.session.attemptId; },
            pollNow: function () { return poll(me); },
            // Diagnostics for the latency harness: the customer's current audio level (RMS), from the
            // panel's own meter (the audio plays in the floating window, so only its meter hears it).
            aiLevel: function () {
                var c = me.call;
                if (!c || !c.aiMeter) { return 0; }
                var buf = new Float32Array(c.aiMeter.node.fftSize);
                c.aiMeter.node.getFloatTimeDomainData(buf);
                var sum = 0;
                for (var i = 0; i < buf.length; i++) { sum += buf[i] * buf[i]; }
                return Math.sqrt(sum / buf.length);
            },
        };
    }

    // Resize the floating window to a content height (the browser adds its own title bar; it may refuse).
    function fit(me, height) {
        try {
            var frame = Math.max(0, me.pip.outerHeight - me.pip.innerHeight);
            me.pip.resizeTo(me.pip.outerWidth, height + frame);
        } catch (e) { /* the browser may refuse */ }
    }

    function say(me, kind, text) {
        if (!me.ui) { return; }
        var target = kind === 'error' ? me.ui.error : me.ui.info;
        var other = kind === 'error' ? me.ui.info : me.ui.error;
        target.textContent = text || '';
        target.hidden = !text;
        if (text) { other.hidden = true; }
    }

    function show(me, which, on) {
        if (me.ui && me.ui[which]) { me.ui[which].hidden = !on; }
    }

    function setDisabled(me, on) {
        ['start', 'finish', 'cancel', 'mute', 'end'].forEach(function (k) { if (me.ui[k]) { me.ui[k].disabled = on; } });
    }

    // Call, order and training status stay as data (for the listing, the tests and assistive tech) instead
    // of three status rows on screen; what the trainee must act on is said in the single note line.
    function callStatus(me, text) { if (me.root) { me.root.setAttribute('data-call', text); } }
    function orderStatus(me, text) { if (me.root) { me.root.setAttribute('data-order', text); } }
    function trainingStatus(me, text) { if (me.root) { me.root.setAttribute('data-training', text); } }

    // ONE status line, set only from the voice engine's own events (and the call lifecycle).
    function setState(me, text, mode) {
        if (!me.ui) { return; }
        me.ui.state.textContent = text;
        me.root.setAttribute('data-mode', mode || '');
    }

    function buttons(me, phase) {
        me.phase = phase;
        if (!me.ui) { return; }
        var live = phase === 'live' || phase === 'connecting';
        var over = me.training === 'COMPLETED' || me.training === 'CANCELLED';
        me.root.setAttribute('data-phase', phase);
        me.ui.start.hidden = live || over;
        me.ui.start.disabled = phase === 'connecting' || over;
        me.ui.start.querySelector('.aot-pip__label').textContent = me.called ? 'Call Again' : 'Connect call';
        me.ui.mute.hidden = !live;
        me.ui.end.hidden = !live;
        me.ui.speaker.hidden = !live;
        me.ui.mute.disabled = phase !== 'live';
        me.ui.end.disabled = !live;
        if (!live) { me.ui.volumeBox.hidden = true; }
        me.ui.timer.hidden = phase === 'idle';
        me.ui.finish.hidden = over;
    }

    /* ---- the call (the session page's logic, drawn here) ------------------------------------------- */

    function bubble(me, role, id) {
        var c = me.call;
        if (!c) { return null; }
        if (id && c.slots[id]) { return c.slots[id]; }
        var doc = me.pip.document;
        var entry = { role: role, text: '' };
        c.transcript.push(entry);
        var li = el(doc, 'li', 'aot-msg aot-msg--' + role + ' is-pending');
        var box = el(doc, 'div', 'aot-msg__bubble');
        box.appendChild(el(doc, 'span', 'aot-msg__who', role === 'customer' ? 'Customer' : 'You'));
        var text = el(doc, 'span', 'aot-msg__text', '…');
        box.appendChild(text);
        li.appendChild(box);
        me.ui.transcript.appendChild(li);
        me.ui.transcript.scrollTop = me.ui.transcript.scrollHeight;
        var slot = { entry: entry, li: li, text: text };
        if (id) { c.slots[id] = slot; }
        return slot;
    }

    function line(me, role, text, id) {
        text = (text || '').trim();
        var slot = bubble(me, role, id);
        if (!slot) { return; }
        if (!text) { drop(me, slot); return; }
        slot.entry.text = text;
        slot.text.textContent = text;
        slot.li.classList.remove('is-pending');
        me.ui.transcript.scrollTop = me.ui.transcript.scrollHeight;
    }

    function drop(me, slot) {
        if (slot.li.parentNode) { slot.li.parentNode.removeChild(slot.li); }
        if (me.call) {
            var i = me.call.transcript.indexOf(slot.entry);
            if (i >= 0) { me.call.transcript.splice(i, 1); }
        }
    }

    function analyser(me, stream) {
        try {
            // This tab's own audio context: it was activated by the Start Training press, so it runs even
            // when the call starts by itself (a context made in the floating window would wait for a click there).
            var Ctx = window.AudioContext || me.pip.AudioContext;
            var ctx = new Ctx();
            var a = ctx.createAnalyser();
            a.fftSize = 256;
            ctx.createMediaStreamSource(stream).connect(a);
            return { ctx: ctx, node: a, data: new Uint8Array(a.frequencyBinCount) };
        } catch (e) {
            return null;
        }
    }

    /*
     * The AI voice orb. Its size follows the REAL audio level — the customer's voice while the voice engine
     * says the customer is speaking, the trainee's microphone while they are heard — and its colour follows
     * the status set from the engine's events. Idle it only breathes slowly; nothing is simulated.
     */
    function level(m) {
        if (!m) { return 0; }
        if (!m.buf) { m.buf = new Float32Array(m.node.fftSize); }
        m.node.getFloatTimeDomainData(m.buf);
        var sum = 0;
        for (var i = 0; i < m.buf.length; i++) { sum += m.buf[i] * m.buf[i]; }
        return Math.min(1, Math.sqrt(sum / m.buf.length) * 4);
    }

    var ORB = {
        '': ['#6366f1', '#22d3ee'], speaking: ['#10b981', '#22d3ee'], listening: ['#6366f1', '#a78bfa'],
        thinking: ['#8b5cf6', '#6366f1'], connecting: ['#64748b', '#6366f1'], ended: ['#475569', '#334155'],
        failed: ['#ef4444', '#7f1d1d'], done: ['#10b981', '#059669'],
    };

    function draw(me) {
        if (!me.pip || me.pip.closed || !me.ui || !me.ui.orb) { return; }
        var c = me.ui.orb;
        var w = c.clientWidth || 160;
        var h = c.clientHeight || 160;
        var ratio = me.pip.devicePixelRatio || 1;
        if (c.width !== Math.round(w * ratio) || c.height !== Math.round(h * ratio)) {
            c.width = Math.round(w * ratio);
            c.height = Math.round(h * ratio);
        }
        var g = c.getContext('2d');
        g.setTransform(ratio, 0, 0, ratio, 0, 0);
        g.clearRect(0, 0, w, h);
        var call = me.call;
        var mode = me.root.getAttribute('data-mode') || '';
        var lv = 0;
        if (call && call.aiSpeaking) { lv = level(call.aiMeter); } else if (call && call.userSpeaking) { lv = level(call.micMeter); }
        me.orbLevel = (me.orbLevel || 0) * 0.75 + lv * 0.25;
        var t = Date.now() / 1000;
        var breathe = mode === 'thinking' || mode === 'connecting' ? 0.06 * Math.sin(t * 4) : (call ? 0.015 : 0.03) * Math.sin(t * 1.6);
        var edge = Math.min(w, h) * 0.49;
        var base = Math.min(w, h) * 0.27;
        var r = Math.min(edge * 0.72, base * (1 + breathe + me.orbLevel * 0.3));
        var colours = ORB[mode] || ORB[''];
        var cx = w / 2;
        var cy = h / 2;
        // Soft halo rings that widen with the voice (always inside the canvas).
        for (var k = 3; k >= 1; k--) {
            g.beginPath();
            g.arc(cx, cy, Math.min(edge, r * (1 + k * (0.1 + me.orbLevel * 0.12))), 0, Math.PI * 2);
            g.fillStyle = colours[0];
            g.globalAlpha = 0.06 * (4 - k) * (call ? 1 : 0.6);
            g.fill();
        }
        g.globalAlpha = 1;
        var grad = g.createRadialGradient(cx - r * 0.35, cy - r * 0.35, r * 0.1, cx, cy, r);
        grad.addColorStop(0, colours[1]);
        grad.addColorStop(1, colours[0]);
        g.beginPath();
        g.arc(cx, cy, r, 0, Math.PI * 2);
        g.fillStyle = grad;
        g.fill();
        me.pip.requestAnimationFrame(function () { draw(me); });
    }

    function send(me, event) {
        var c = me.call;
        if (c && c.transport) { c.transport.send(event); return; }
        if (c && c.dc && c.dc.readyState === 'open') { c.dc.send(JSON.stringify(event)); }
    }

    function activity(me) {
        if (me.call) { me.call.lastActivity = Date.now(); me.call.askedIfThere = false; }
    }

    function tick(me) {
        var c = me.call;
        if (!c || !c.connectedAt) { return; }
        var s = Math.floor((Date.now() - c.connectedAt) / 1000);
        me.ui.timer.textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
        var limits = me.session.limits || {};
        if (s >= limits.maxCallSeconds) {
            hangUp(me, 'The call reached its time limit.', 'time_limit');
            return;
        }
        holdCheck(me, s);
        var idle = (Date.now() - c.lastActivity) / 1000;
        // After "one moment" / "let me check", a longer wait before checking in (see HOLD_ON).
        var askAfter = c.askedToWait ? (limits.silenceWaitSeconds || limits.silenceAskSeconds) : limits.silenceAskSeconds;
        if (!c.userSpeaking && !c.aiSpeaking && !c.responding && !c.ending) {
            if (!c.askedIfThere && idle >= askAfter) {
                c.askedIfThere = true;
                send(me, { type: 'response.create', response: { instructions: 'The employee has gone quiet. Briefly ask if they are still there. Do not order anything new in this reply.', tool_choice: 'none' } });
            } else if (c.askedIfThere && idle >= askAfter + limits.silenceEndSeconds) {
                hangUp(me, 'Nobody answered, so the customer hung up. You can call again.', 'silence');
            }
        }
    }

    function onEvent(me, e) {
        var c = me.call;
        if (!c) { return; }
        if (c.metrics) { c.metrics.event(e); }
        switch (e.type) {
            case 'input_audio_buffer.speech_started':
                // After the customer's last words nothing the employee says reopens the call (see closing()).
                if (c.closing) { break; }
                c.userSpeaking = true;
                c.heardEmployee = true;
                c.employeeSpokeAt = Date.now();
                activity(me);
                setState(me, 'Listening…', 'listening');
                if (c.typingCall && c.answerTyping) { c.answerTyping(); }
                if (c.ending && !c.orderSubmitted) {
                    window.clearTimeout(c.endTimer);
                    c.ending = false;
                }
                if (c.orderSubmitted && ((!c.saidGoodbye && !c.goodbyeDone) || c.closeQuietMs)) {
                    // Talking before the customer's goodbye: the line stays open for their answer (within limits).
                    c.endDeadline = Math.min(c.goodbyeSince + 30000, Math.max(c.endDeadline, Date.now() + 12000));
                }
                break;
            case 'input_audio_buffer.speech_stopped':
                c.userSpeaking = false;
                activity(me);
                setState(me, 'Thinking…', 'thinking');
                break;
            case 'response.created':
                c.respStartedAt = Date.now();
                // A reply starting after the closing is never let through: the line closes now.
                if (c.closing) { maybeEnd(me); break; }
                c.responding = true;
                break;
            case 'output_audio_buffer.started':
                if (c.closing && Date.now() - c.closingAt > 50 && !c.aiSpeaking) { hangUp(me, '', c.endReason || 'order_complete'); return; }
                c.aiSpeaking = true;
                c.audioStartedAt = Date.now();
                setState(me, 'Speaking…', 'speaking');
                break;
            case 'output_audio_buffer.stopped':
            case 'output_audio_buffer.cleared':
                c.aiSpeaking = false;
                activity(me);
                setState(me, 'Listening…', 'listening');
                maybeEnd(me);
                break;
            case 'response.done':
                c.responding = false;
                activity(me);
                var output = (e.response && e.response.output) || [];
                // Did the customer say anything out loud in this reply (or only call a tool)?
                var spoke = output.some(function (item) { return item.type === 'message'; });
                output.forEach(function (item) {
                    if (item.type === 'function_call') { tool(me, item, spoke); }
                });
                if (spoke) { c.customerSpokeAt = Date.now(); }
                goodbyeProgress(me, c, e.response, spoke);
                // Once the order is in, the customer's reply to the employee (begun after the order was found) is its
                // last word: their "…thank you, goodbye" was just answered.
                if (spoke && me.call === c && c.orderSubmitted && !c.closeQuietMs && (e.response && e.response.status) === 'completed' && c.respStartedAt >= c.goodbyeSince) { closing(me); }
                maybeEnd(me);
                break;
            case 'input_audio_buffer.committed':
                bubble(me, 'agent', e.item_id);
                break;
            case 'conversation.item.input_audio_transcription.completed':
                line(me, 'agent', e.transcript, e.item_id);
                c.askedToWait = holdOn(e.transcript);
                break;
            case 'conversation.item.input_audio_transcription.failed':
                if (c.slots[e.item_id]) { drop(me, c.slots[e.item_id]); }
                break;
            case 'response.output_item.added':
                if (e.item && e.item.type === 'message') { bubble(me, 'customer', e.item.id); }
                break;
            case 'response.output_audio_transcript.done':
                line(me, 'customer', e.transcript, e.item_id);
                break;
            default:
                break;
        }
    }

    function tool(me, item, spoke) {
        var args = {};
        try { args = JSON.parse(item.arguments || '{}'); } catch (err) { args = {}; }
        // A delivery address given in parts: the page itself gives the employee time to type (no server call).
        if (item.name === 'wait_for_typing') { typingPause(me, item); return; }
        // The customer has said goodbye: the "order placed" prompt must not ask for a second one. A hang-up with
        // nothing said, after the order was placed and before any goodbye (seen on a real call), is not one: the
        // customer is asked for it out loud first.
        var silent = item.name === 'end_call' && !!me.call && !spoke && !!me.call.orderSubmitted && !me.call.goodbyeDone;
        if (item.name === 'end_call' && me.call && !silent) { me.call.saidGoodbye = true; }
        var fields = { name: item.name, reason: args.reason || '' };
        // Gemini's read-back check: what the employee read back, for the server to compare with the order.
        if (item.name === 'check_read_back') { fields.args = item.arguments || '{}'; }
        // A hang-up is judged by the conversation (see SessionController::tool): what was said, and whether this
        // request answers the one check the customer was given.
        if (item.name === 'end_call' && me.call) {
            // The employee's latest words are often transcribed a second or two after the customer has answered them
            // (live, 2026-12-10: 2.4 s): wait for them (at most 3 s), or the server judges an older line.
            var c0 = me.call;
            var asked = Date.now();
            (function ready() {
                if (me.call !== c0) { return; }
                if (pendingWords(c0) && Date.now() - asked < 3000) { window.setTimeout(ready, 150); return; }
                endContext(c0, fields);
                ask();
            })();
            return;
        }
        ask();
        function ask() {
            // Once the training is completed (its Practice Order arrived during the call) the attempt is closed and the
            // server no longer answers its tool calls (a 404 in the console, live test 2026-12-11); a hang-up after the
            // placed order is allowed anyway, so it is answered here, as the server answers an allowed one.
            var answer = item.name === 'end_call' && me.training === 'COMPLETED'
                ? Promise.resolve({ ok: true, status: 200, data: { allow: true, output: { ok: true } } })
                : request(me.session.urls.tool, 'POST', fields, me.token);
            answer.then(function (r) {
                if (!me.call) { return; }
                if (!r.ok && me.call.metrics) { me.call.metrics.toolFailed(); }
                var output = (r.data && r.data.output) || { ok: false };
                send(me, { type: 'conversation.item.create', item: { type: 'function_call_output', call_id: item.call_id, output: JSON.stringify(output) } });
                // Hang up when the order has been placed: the server allows it once the trainee has submitted the
                // Practice Order (or the order was already found during the call — the attempt is then completed and no
                // longer answers tool calls). Before that the AI never ends the call (the server's `call_continues`, or
                // no answer at all): see refuseEnd(). An earlier scenario's own refusal (food still to order) keeps the
                // call going as before.
                var placed = me.training === 'COMPLETED' || me.call.orderSubmitted;
                if (item.name === 'end_call' && !placed && (!r.ok || (!r.data.allow && output.call_continues === true))) {
                    refuseEnd(me, spoke, r.ok ? output : null);
                    return;
                }
                if (item.name === 'end_call' && (r.data.allow || placed)) {
                    // The customer said goodbye: hang up once it has been heard (never cut it off).
                    me.call.ending = true;
                    me.call.endReason = me.call.orderSubmitted ? 'order_submitted' : (args.reason === 'employee_asked' ? 'employee_asked' : 'order_complete');
                    me.call.endDeadline = Date.now() + 15000;
                    // A spoken goodbye is the closing; so is a silent hang-up before the order is in (its goodbye was said
                    // earlier — the instructions say to hang up without a second one). After the order is in, a hang-up
                    // with nothing said since is asked for its one spoken goodbye first.
                    if (silent) { askGoodbye(me, me.call, true); } else if (spoke || !me.call.orderSubmitted) { closing(me); return; }
                    maybeEnd(me);
                    return;
                }
                send(me, { type: 'response.create' });
            });
        }
    }

    /* The employee's latest words are still being transcribed (their line is still empty). */
    function pendingWords(c) {
        for (var i = c.transcript.length - 1; i >= 0; i--) {
            if (c.transcript[i].role !== 'customer') { return c.transcript[i].text === ''; }
        }
        return false;
    }

    /*
     * For the server's hang-up rule: everything the customer has said, the employee's latest words, and whether the
     * customer was asked to check since the employee last spoke — its answer is then final (2026-12-10).
     */
    function endContext(c, fields) {
        var said = [];
        var heard = '';
        c.transcript.forEach(function (l) {
            if (!l.text) { return; }
            if (l.role === 'customer') { said.push(l.text); } else { heard = l.text; }
        });
        fields.said = JSON.stringify(said.slice(-80));
        fields.heard = heard.slice(-500);
        fields.checked = c.refusedAt && (c.employeeSpokeAt || 0) <= c.refusedAt ? '1' : '';
    }

    function isGemini(me) {
        return !!(me.session && me.session.provider && me.session.provider.id === 'gemini');
    }

    /*
     * The server asked the customer to check before hanging up (2026-12-10, both providers): the employee had not
     * wrapped up, or the customer had not said its whole order yet (on a training call an early "Bye, thank you" ended
     * the call before anything was ordered). The line stays open and the order is looked for every 2 s (as for
     * Gemini's held hang-up: once it is in, the call ends the usual way, no second goodbye if the customer had the
     * last word). The customer hears the check in its own provider's words (end_call_refused.md) once per employee
     * turn and says what it still needs ("Wait, I haven't placed my order yet.") — or, if the employee clearly ends
     * the call, hangs up again: that request is final (`checked`, see endContext), so an employee who insists is
     * never kept on the line. An unanswered request (no output) is held silently. Hang up, Finish, Cancel, the
     * silence and time limits, a dropped line and Call Again end a call exactly as before.
     */
    function refuseEnd(me, spoke, output) {
        var c = me.call;
        if (!c) { return; }
        c.held = true;
        c.saidGoodbye = false;
        if (spoke) {
            c.heldBye = Date.now();
        } else if (c.heldBye) {
            // Its goodbye was said before; this silent hang-up answers the employee's goodbye: the customer's last word.
            c.customerSpokeAt = Date.now();
        }
        activity(me);
        if (me.polling) { poll(me); }
        if (!output || (c.refusedAt && (c.employeeSpokeAt || 0) <= c.refusedAt)) { return; }
        c.refusedAt = Date.now();
        // OpenAI reads the end_call result just sent and answers on its own instructions; Gemini's end_call is never
        // answered (voice.js), so it hears the same words as a phone-system note.
        if (isGemini(me)) {
            send(me, { type: 'response.create', response: { instructions: String(output.message || '') } });
        } else {
            send(me, { type: 'response.create' });
        }
    }

    /*
     * The customer has given one part of its delivery address and more is to come (wait_for_typing — Gemini only since
     * live round 4; OpenAI paces the address with its instructions — 2026-12-10, client: "people need to type, so wait a
     * slight moment"). Neither provider can pause in the middle of
     * speaking, so the pause is here: once the customer's words have been heard and the line has been quiet for the
     * typing time (limits.typingPauseMs), it is told to go on and gives the next part — without the employee having to
     * say "one moment". The employee speaking first ends the wait at once and is answered instead (see onEvent).
     */
    function typingPause(me, item) {
        var c = me.call;
        if (!c) { return; }
        var started = Date.now();
        var pause = Math.max(0, Number(me.session.limits.typingPauseMs) || 0);
        window.clearTimeout(c.typingTimer);
        c.typingCall = item.call_id;
        function answer(goOn, note) {
            if (me.call !== c || c.typingCall !== item.call_id) { return; }
            c.typingCall = null;
            window.clearTimeout(c.typingTimer);
            send(me, { type: 'conversation.item.create', item: { type: 'function_call_output', call_id: item.call_id, output: JSON.stringify({ ok: true, go_on: goOn, note: note }) } });
            // Gemini's tool is BLOCKING: its answer lets it go on by itself. OpenAI is asked for the next part.
            if (goOn && !isGemini(me)) { send(me, { type: 'response.create' }); }
        }
        c.answerTyping = function () { answer(false, 'The employee is talking: listen and answer them.'); };
        (function check() {
            if (me.call !== c || c.typingCall !== item.call_id) { return; }
            if (c.closing || c.ending) {
                // The call is ending: nothing more of the address is asked for. Gemini is left unanswered — an answer
                // would let it speak on as the line closes, and its next prompt drops the pending call anyway.
                if (isGemini(me)) { c.typingCall = null; } else { answer(false, 'The call is ending.'); }
                return;
            }
            var quietSince = Math.max(c.lastActivity || 0, started);
            if (!c.aiSpeaking && !c.userSpeaking && !c.responding && Date.now() - quietSince >= pause) {
                answer(true, 'Go on: say only the next part of the address, nothing else.');
                return;
            }
            c.typingTimer = window.setTimeout(check, 150);
        })();
    }

    /* Each second while a hang-up is held: look for the order (every 2 s). The silence rule in tick still applies. */
    function holdCheck(me, s) {
        var c = me.call;
        if (!c || !c.held || c.ending || c.orderSubmitted) { return; }
        if (me.polling && s % 2 === 0) { poll(me); }
    }

    /*
     * The closing (2026-12-09, both providers): the customer has said its last words — its spoken goodbye with end_call
     * (Gemini's, before the order is in, is held by holdEnd instead: the premature-ending safeguard), its goodbye once
     * the order is in, or, once the order is in, its answer to the employee's latest words. Before this, an employee's
     * "Bye!" after the customer's goodbye reopened the call (speech cancelled the hang-up) and the AI answered it with
     * another goodbye — and again — because the microphone still reached it. Now: the microphone stops reaching the AI
     * (no further reply can start), the employee's speech changes nothing, the line closes as soon as the customer's
     * audio has played, and a reply that starts anyway ends the call at once. Entered once; hangUp is idempotent.
     */
    function closing(me) {
        var c = me.call;
        if (!c || c.closing) { return; }
        c.closing = true;
        c.closingAt = Date.now();
        c.held = false;
        c.ending = true;
        c.responding = false;
        c.closeQuietMs = 0;
        c.endReason = c.orderSubmitted ? 'order_submitted' : (c.endReason || 'order_complete');
        c.endDeadline = Math.min(c.endDeadline || Infinity, c.closingAt + 15000);
        if (c.mic) { c.mic.getAudioTracks().forEach(function (t) { t.enabled = false; }); }
        send(me, { type: 'input_audio_buffer.clear' });
        maybeEnd(me);
    }

    function maybeEnd(me) {
        var c = me.call;
        if (!c || !c.ending) { return; }
        window.clearTimeout(c.endTimer);
        // After a placed order the line closes only once the customer's goodbye has been said (or at the deadline).
        var awaitingGoodbye = !c.closing && c.orderSubmitted && !c.saidGoodbye && !c.goodbyeDone;
        // After a held hang-up (Gemini): nobody talking for a moment, counted from when the order was found too.
        var notQuiet = !c.closing && !!c.closeQuietMs && (c.userSpeaking || Date.now() - Math.max(c.lastActivity, c.goodbyeSince || 0) < c.closeQuietMs);
        if ((c.aiSpeaking || (c.responding && !c.closing) || awaitingGoodbye || notQuiet) && Date.now() < c.endDeadline) {
            c.endTimer = window.setTimeout(function () { maybeEnd(me); }, 300);
            return;
        }
        c.endTimer = window.setTimeout(function () {
            if (me.call && me.call.ending) {
                hangUp(me, '', me.call.endReason || 'order_complete');
            }
        }, 600);
    }

    function openMicrophone() {
        var wanted = { audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } };
        return navigator.mediaDevices.getUserMedia(wanted).catch(function (err) {
            if (err && (err.name === 'OverconstrainedError' || err.name === 'ConstraintNotSatisfiedError')) {
                return navigator.mediaDevices.getUserMedia({ audio: true });
            }
            throw err;
        }).catch(function (err) {
            var name = (err && err.name) || 'Error';
            var message = name === 'NotAllowedError' ? 'The microphone is not allowed for this site. Allow it in the address bar of the training tab, then press Connect call.'
                : name === 'NotFoundError' ? 'No microphone was found. Connect a microphone or headset, then press Connect call.'
                    : name === 'NotReadableError' ? 'The microphone is being used by another app. Close it, then press Connect call.'
                        : 'The microphone could not start (' + name + '). Press Connect call.';
            throw new Error(message);
        });
    }

    function startCall(me) {
        if (me.call || me.training === 'COMPLETED' || me.training === 'CANCELLED') { return; }
        say(me, 'info', '');
        say(me, 'error', '');
        me.call = { transcript: [], slots: {}, lastActivity: Date.now(), aiSpeaking: false, userSpeaking: false, responding: false };
        var c = me.call;
        buttons(me, 'connecting');
        setState(me, 'Connecting…', 'connecting');
        callStatus(me, 'Connecting…');
        // The call's measurements (voice.js): the same definitions whichever provider voices the customer.
        if (window.AotVoice) {
            c.metrics = window.AotVoice.metrics({
                micLevel: function () { return window.AotVoice.rms(c.micMeter); },
                aiLevel: function () { return window.AotVoice.rms(c.aiMeter); },
                timers: me.pip || window,
            });
        }
        openMicrophone().then(function (mic) {
            c.mic = mic;
            if (me.call !== c) { mic.getTracks().forEach(function (t) { t.stop(); }); return null; }
            c.micMeter = analyser(me, mic);
            // The attempt's own provider, as the server described it: Gemini Live has its own transport.
            if (me.session.provider && me.session.provider.id === 'gemini') { return startGemini(me, c, mic); }
            var pc = new window.RTCPeerConnection();
            c.pc = pc;
            // The customer's voice plays from THIS tab: it was activated by the Start Training press, so the
            // browser lets it play even though the call starts by itself (the floating window has had no press).
            c.audio = document.createElement('audio');
            c.audio.autoplay = true;
            c.audio.hidden = true;
            c.audio.volume = Number(me.ui.volume.value);
            me.audio = c.audio;
            document.body.appendChild(c.audio);
            pc.ontrack = function (ev) {
                c.audio.srcObject = ev.streams[0];
                c.remoteStream = ev.streams[0];
                if (c.connectedAt && !c.recorder) { startRecording(me, c); }
                c.aiMeter = analyser(me, ev.streams[0]);
                var p = c.audio.play();
                if (p && p.catch) {
                    p.catch(function () {
                        say(me, 'info', 'Click in this panel to hear the customer.');
                        me.pip.document.addEventListener('click', function retry() { me.pip.document.removeEventListener('click', retry); if (c.audio) { c.audio.play().catch(function () { /* still blocked */ }); } say(me, 'info', ''); });
                    });
                }
            };
            mic.getAudioTracks().forEach(function (t) { pc.addTrack(t, mic); });
            var dc = pc.createDataChannel('oai-events');
            c.dc = dc;
            dc.addEventListener('open', function () { opened(me, c); });
            dc.addEventListener('message', function (m) { try { onEvent(me, JSON.parse(m.data)); } catch (err) { /* not ours */ } });
            pc.addEventListener('connectionstatechange', function () {
                if (pc.connectionState === 'failed') { hangUp(me, 'The call dropped. Press Call Again — the customer calls back.', 'lost'); }
            });
            return pc.createOffer().then(function (offer) {
                return pc.setLocalDescription(offer).then(function () {
                    var headers = { 'Content-Type': 'application/sdp', 'X-CSRF-Token': me.token, 'X-Requested-With': 'fetch' };
                    // This panel's previous call, which this one replaces (its call-done may still be on the way).
                    if (me.lastCall) { headers['X-Replaces-Call'] = String(me.lastCall); }
                    return window.fetch(me.session.urls.connect, { method: 'POST', body: offer.sdp, credentials: 'same-origin', headers: headers });
                });
            }).then(function (r) {
                if (!r.ok) { return r.json().catch(function () { return {}; }).then(function (d) { throw new Error(d.error || 'The call could not start.'); }); }
                // The server's number for this call: heartbeats and call-done name it, so a late event from an
                // older call can never end this one.
                c.callNo = Number(r.headers.get('X-Call')) || null;
                c.recording = r.headers.get('X-Recording') === '1';
                me.lastCall = c.callNo;
                return r.text();
            }).then(function (sdp) {
                if (me.call === c) { return pc.setRemoteDescription({ type: 'answer', sdp: sdp }); }
                return null;
            });
        }).catch(function (err) {
            hangUp(me, (err && err.message) || 'The call could not start.', 'failed');
        });
    }

    /* The line is open (OpenAI's data channel, or Gemini's session set up): the same start for every provider. */
    function opened(me, c) {
        if (me.call !== c) { return; }
        c.connectedAt = Date.now();
        if (c.metrics) { c.metrics.connected(); }
        c.timer = me.pip.setInterval(function () { tick(me); }, 1000);
        me.called = true;
        buttons(me, 'live');
        callStatus(me, 'In progress');
        rowState(me, 'IN_PROGRESS');
        startHeartbeat(me, c);
        startRecording(me, c);
        activity(me);
        // Connected. Like a real call, the employee speaks first ("Thank you for calling…"): the customer
        // answers that. If nobody says anything for a few seconds, the customer says only "Hello?".
        setState(me, 'Ready for conversation', 'listening');
        c.helloTimer = window.setTimeout(function () {
            if (me.call !== c || c.heardEmployee || c.responding || c.aiSpeaking || c.ending) { return; }
            send(me, { type: 'response.create', response: { instructions: 'The employee picked up the phone but has not said anything yet. Say only a short, natural "Hello?" and nothing else — nothing about your order.', tool_choice: 'none' } });
        }, HELLO_MS);
        if (me.training === 'MATCHED_WAITING_CALL') { goodbye(me); }
    }

    /*
     * Google Gemini Live: this server answers the connect request with a short-lived, single-use token whose
     * session it locked (model, voice, the customer and order); voice.js opens the WebSocket and turns Gemini's
     * messages into the events onEvent already handles. No key and no order ever reach this page.
     */
    function startGemini(me, c, mic) {
        if (!window.AotVoice || !window.WebSocket || !window.AudioWorkletNode) {
            throw new Error('This browser cannot run the Google Gemini call (it needs a current Chrome or Edge).');
        }
        var headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': me.token, 'X-Requested-With': 'fetch', Accept: 'application/json' };
        if (me.lastCall) { headers['X-Replaces-Call'] = String(me.lastCall); }
        return window.fetch(me.session.urls.connect, { method: 'POST', body: '{}', credentials: 'same-origin', headers: headers }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) {
                if (!r.ok) { throw new Error(d.error || 'The call could not start.'); }
                c.callNo = Number(r.headers.get('X-Call')) || null;
                c.recording = r.headers.get('X-Recording') === '1';
                me.lastCall = c.callNo;
                return d;
            });
        }).then(function (cfg) {
            if (me.call !== c) { return; }
            if (typeof cfg.url !== 'string' || !/^wss?:\/\//.test(cfg.url)) { throw new Error('The call could not start.'); }
            c.transport = window.AotVoice.gemini({
                url: cfg.url,
                model: cfg.model,
                mic: mic,
                volume: Number(me.ui.volume.value),
                outputRate: cfg.outputRate || 24000,
                toolScheduling: !!cfg.toolScheduling,
                onOpen: function () { opened(me, c); },
                onEvent: function (e) { if (me.call === c) { onEvent(me, e); } },
                onClose: function (reason, message) { if (me.call === c) { hangUp(me, message, reason); } },
            });
            // The volume control and the orb's meter, as for the OpenAI audio element.
            me.audio = c.transport.volumeControl;
            c.aiMeter = analyser(me, c.transport.outputStream);
        });
    }

    /*
     * Training call recording (owner request 2026-12-10): every Nth training of a person is recorded — the server
     * decided when the attempt's first call connected and says so with X-Recording. Both sides are recorded from the
     * call's own streams (the microphone and the AI customer's audio — OpenAI's remote track or Gemini's received audio,
     * both before the trainee's volume, which only sets what they hear), from the moment the line opens, so the
     * employee's greeting and the customer's first words are in it. voice.js sends it in parts as the call goes on. Nothing about the call depends on it: a browser that cannot record, or a
     * failed upload, only means no (or a partial) recording.
     */
    function startRecording(me, c) {
        if (c.recorder || !c.recording || !me.session.urls.recording || !window.AotVoice || !window.AotVoice.recorder) { return; }
        var ai = c.transport ? (c.transport.recordStream || c.transport.outputStream) : c.remoteStream;
        if (!ai || !c.mic) { return; }
        try {
            c.recorder = window.AotVoice.recorder({ mic: c.mic, ai: ai, url: me.session.urls.recording, finishUrl: me.session.urls.recordingFinish, call: c.callNo, token: me.token });
        } catch (e) {
            c.recorder = null;
        }
        if (c.recorder && me.ui && me.ui.recNotice) { me.ui.recNotice.hidden = false; }
    }

    /*
     * While a call is live the browser says so every few seconds (with the conversation so far). A call
     * that stops saying so — a crash, a closed browser, a lost connection — is closed by the server after
     * the stale limit, its words kept and the attempt left open: the trainee simply presses Call Again.
     * The timer belongs to THIS window (not the floating one), so closing the panel does not silence it
     * before the call is hung up; it is cleared with the call.
     */
    function startHeartbeat(me, c) {
        var every = Math.max(3, Number((me.session.limits || {}).heartbeatSeconds) || 20) * 1000;
        var beat = function () {
            if (me.call !== c || !c.callNo) { return; }
            // A completed training's attempt is closed: nothing to keep alive (the server answers 404); the words are
            // saved by call-done when the line closes.
            if (me.training === 'COMPLETED') { return; }
            request(me.session.urls.heartbeat, 'POST', {
                call: c.callNo,
                transcript: JSON.stringify(c.transcript.filter(function (l) { return l.text !== ''; }))
            }, me.token).then(function (r) {
                // Another window took over this training's call: this one stops (its words are kept).
                if (r.status === 409 && me.call === c) { hangUp(me, 'This call continued in another window.', 'superseded'); }
            }, function () { /* offline for a moment: the next beat tries again */ });
        };
        c.beat = window.setInterval(beat, every);
    }

    function toggleMute(me) {
        var c = me.call;
        if (!c || !c.mic) { return; }
        c.muted = !c.muted;
        c.mic.getAudioTracks().forEach(function (t) { t.enabled = !c.muted; });
        setIcon(me, me.ui.mute, c.muted ? 'micOff' : 'mic');
        me.ui.mute.classList.toggle('is-off', !!c.muted);
        me.ui.mute.setAttribute('aria-label', c.muted ? 'Unmute microphone' : 'Mute microphone');
        me.ui.mute.title = c.muted ? 'Unmute microphone' : 'Mute microphone';
    }

    function hangUp(me, message, reason) {
        var c = me.call;
        if (!c) { return; }
        me.call = null;
        if (c.recorder) {
            // A call that ended normally (goodbye, Hang up, Finish, the time or silence limit) closes a complete
            // recording; a dropped line or a closed panel may have lost the last moments (partial).
            try { c.recorder.stop(['lost', 'failed', 'superseded', 'panel_closed'].indexOf(reason) < 0, c.connectedAt ? (Date.now() - c.connectedAt) / 1000 : 0); } catch (e) { /* never the call's problem */ }
            c.recorder = null;
        }
        if (me.ui && me.ui.recNotice) { me.ui.recNotice.hidden = true; }
        window.clearTimeout(c.endTimer);
        window.clearTimeout(c.helloTimer);
        window.clearTimeout(c.typingTimer);
        c.typingCall = null;
        window.clearInterval(c.beat);
        if (me.pip && !me.pip.closed) { me.pip.clearInterval(c.timer); }
        try { if (c.dc) { c.dc.close(); } } catch (e) { /* closed */ }
        try { if (c.pc) { c.pc.close(); } } catch (e) { /* closed */ }
        var providerStats = c.transport && c.transport.stats ? c.transport.stats() : null;
        if (c.transport) { c.transport.close(); }
        if (c.mic) { c.mic.getTracks().forEach(function (t) { t.stop(); }); }
        if (c.audio) { c.audio.srcObject = null; if (c.audio.parentNode) { c.audio.parentNode.removeChild(c.audio); } }
        [c.micMeter, c.aiMeter].forEach(function (m) { if (m && m.ctx) { m.ctx.close(); } });
        Object.keys(c.slots).forEach(function (k) {
            var sl = c.slots[k];
            if (sl.entry.text === '' && sl.li.parentNode) { sl.li.parentNode.removeChild(sl.li); }
        });
        if (c.connectedAt) {
            // keepalive: the call's record is saved even when the page is being closed.
            request(me.session.urls.callDone, 'POST', {
                call: c.callNo || '',
                seconds: Math.round((Date.now() - c.connectedAt) / 1000),
                reason: reason,
                transcript: JSON.stringify(c.transcript.filter(function (l) { return l.text !== ''; })),
                metrics: c.metrics ? JSON.stringify(c.metrics.summary(providerStats)) : ''
            }, me.token, true);
        } else if (c.metrics) {
            c.metrics.summary(null); // stops its timer
        }
        if (!me.ui) { me.phase = 'ended'; return; }
        buttons(me, reason === 'failed' ? 'idle' : 'ended');
        setState(me, reason === 'failed' ? 'Connection failed' : 'Call ended', reason === 'failed' ? 'failed' : 'ended');
        callStatus(me, reason === 'failed' ? 'Not connected' : 'Ended');
        if (reason === 'failed' || reason === 'lost') { say(me, 'error', message); } else if (message) { say(me, 'info', message); }
        if (me.training === 'COMPLETED') {
            completedView(me);
        } else if (me.training !== 'CANCELLED' && reason !== 'failed') {
            trainingStatus(me, 'Awaiting Order Submission');
            rowState(me, 'AWAITING');
            // The call is over: the order may already be waiting.
            if (me.polling) { poll(me); }
        }
    }

    /* ---- completion ----------------------------------------------------------------------------------- */

    function startPolling(me) {
        if (me.polling) { return; }
        me.pollStarted = Date.now();
        me.polling = me.pip.setInterval(function () { poll(me); }, POLL_MS);
    }

    function stopPolling(me) {
        if (me.polling && me.pip && !me.pip.closed) { me.pip.clearInterval(me.polling); }
        me.polling = null;
    }

    /* The cheap check: only file names, no import. A NEW file is the only thing that triggers Finish. */
    function poll(me) {
        if (!me.session || me.finishing || me.training === 'COMPLETED' || me.training === 'CANCELLED') { return Promise.resolve(); }
        if (Date.now() - me.pollStarted > POLL_LIMIT_MS) {
            stopPolling(me);
            say(me, 'info', 'Stopped checking for your Practice Order automatically. Press Finish Training once you have submitted it.');
            return Promise.resolve();
        }
        return request(me.session.urls.status, 'GET').then(function (r) {
            if (!r.ok) { return; }
            if (r.data.status === 'COMPLETED') { return finish(me, false); }
            if (r.data.status === 'CANCELLED') { me.training = 'CANCELLED'; trainingStatus(me, 'Cancelled'); stopPolling(me); return; }
            var fresh = (r.data.files || []).filter(function (f) { return !me.seen[f]; });
            if (fresh.length === 0) { return; }
            fresh.forEach(function (f) { me.seen[f] = true; });
            orderStatus(me, 'Checking the submitted order…');
            return finish(me, false);
        });
    }

    function finish(me, manual) {
        // A press always ends a live call first (2026-12-10: pressed while the order was being checked by the poll,
        // or during the goodbye after a placed order, it returned here and the call stayed connected).
        if (manual && me.call) { hangUp(me, '', 'finish'); }
        if (me.finishing || me.training === 'COMPLETED') { return Promise.resolve(); }
        me.finishing = true;
        me.ui.finish.disabled = true;
        if (manual) { orderStatus(me, 'Checking your Practice Order…'); }
        return request(me.session.urls.finish, 'POST', {}, me.token).then(function (r) {
            me.finishing = false;
            me.ui.finish.disabled = false;
            if (r.data.status === 'COMPLETED') {
                me.training = 'COMPLETED';
                me.resultUrl = r.data.url;
                me.score = r.data.score;
                orderStatus(me, 'Submitted and matched');
                stopPolling(me);
                if (me.call) {
                    // Order placed while the customer is still on the line: one short goodbye, then hang up.
                    me.training = 'COMPLETED';
                    trainingStatus(me, 'Completing — the customer is saying goodbye');
                    goodbye(me);
                } else {
                    completedView(me);
                }
                return;
            }
            if (r.data.status === 'AWAITING') {
                orderStatus(me, r.data.reason === 'not_arrived' ? 'Not submitted yet' : 'Needs attention');
                if (manual || r.data.reason !== 'not_arrived') { say(me, 'info', r.data.message || ''); }
                return;
            }
            if (manual) { say(me, 'info', r.data.message || r.data.error || 'Training could not be finished yet.'); }
        }).catch(function () {
            me.finishing = false;
            me.ui.finish.disabled = false;
            if (manual) { say(me, 'error', 'Could not reach Knowledge Forge. Check the connection and press Finish Training again.'); }
        });
    }

    function goodbye(me) {
        var c = me.call;
        if (!c) { completedView(me); return; }
        if (c.closing) {
            // The customer's last words were already said and the line is closing: it closes as an order placed.
            c.orderSubmitted = true;
            c.endReason = 'order_submitted';
            return;
        }
        // A hang-up already on its way (a pending end timer) must not outlive the order's arrival: from here the
        // goodbye flow decides when the line closes (live test 2026-12-10 — it cut off "your order is in…").
        window.clearTimeout(c.endTimer);
        if (c.held) {
            // A held hang-up (Gemini). The customer had the last word (their goodbye, or their answer to the employee's
            // latest words): no second goodbye is asked. The line still waits for a quiet moment (see maybeEnd), so an
            // employee who is just saying "your order is in" is heard — and answered — first.
            c.held = false;
            c.saidGoodbye = (c.customerSpokeAt || 0) >= (c.employeeSpokeAt || 0);
            c.closeQuietMs = 2500;
        }
        c.orderSubmitted = true;
        c.ending = true;
        c.endReason = 'order_submitted';
        c.goodbyeSince = Date.now();
        c.endDeadline = c.goodbyeSince + 12000;
        askGoodbye(me, c);
        // However the model behaves, the line is released: at most a few seconds after the goodbye.
        window.setTimeout(function () { if (me.call === c) { maybeEnd(me); } }, 12000);
    }

    /*
     * The one goodbye after a placed order, asked once nobody is talking. An employee who starts talking just as it
     * is asked cancels it (seen on a real call: "Great, it will be about forty minutes" right after submitting);
     * the call must not end then. They finish, the customer answers them (that answer is the goodbye) and only if
     * no answer comes is it asked again.
     */
    function askGoodbye(me, c, soon) {
        window.clearTimeout(c.goodbyeTimer);
        if (me.call !== c || c.closing || c.goodbyeAsked || (c.goodbyeAsks || 0) >= 3) { return; }
        // The customer already said goodbye (and asked to end the call): the closing.
        if (c.saidGoodbye || c.goodbyeDone) { if (c.closeQuietMs) { maybeEnd(me); } else { closing(me); } return; }
        if (c.aiSpeaking || c.responding || c.userSpeaking || (!soon && Date.now() - c.lastActivity < 1200)) {
            // Let the current sentence (theirs or the customer's) finish, and the customer's answer begin.
            c.goodbyeTimer = window.setTimeout(function () { askGoodbye(me, c, soon); }, 300);
            return;
        }
        // Spoken only (no tool): the panel closes the line once the goodbye has been heard.
        // OpenAI said the instruction back on a live call ("Let me just say a quick goodbye." — 2026-12-10): its own
        // wording gives the goodbye's words, not the action. Gemini keeps the wording it handled well.
        send(me, { type: 'response.create', response: {
            instructions: isGemini(me)
                ? 'The employee has just placed your order. Say one short, natural goodbye out loud in your own words (for example "Thank you, have a nice day!") and nothing else.'
                : 'Your order is in. Your whole reply is a short goodbye in your own words, like "Great, thank you, bye!"',
            tool_choice: 'none',
        } });
        c.goodbyeAsked = Date.now();
        c.goodbyeAsks = (c.goodbyeAsks || 0) + 1;
    }

    /* After a placed order: has the customer's goodbye been said out loud (or cut off / left unsaid, so ask again)? */
    function goodbyeProgress(me, c, response, spoke) {
        if (!c.orderSubmitted || c.goodbyeDone) { return; }
        var status = (response && response.status) || '';
        if (c.goodbyeAsked && (status === 'cancelled' || (status === 'completed' && !spoke))) {
            // A goodbye the employee talked over near its end was heard: it counts — never a second one.
            if (status === 'cancelled' && c.audioStartedAt > c.goodbyeAsked && Date.now() - c.audioStartedAt >= 800) {
                c.goodbyeDone = true;
                closing(me);
                return;
            }
            c.goodbyeAsked = 0;
            c.goodbyeCut = true;
            askGoodbye(me, c);
        } else if (status === 'completed' && spoke && (c.goodbyeAsked || c.goodbyeCut)) {
            c.goodbyeDone = true;
            closing(me);
        }
    }

    /*
     * Keep the listing row behind the panel truthful without a reload: the Training button's label and the
     * reader's stage chip follow the session (the same labels the server renders).
     */
    // The listing's short labels (TrainingAttempt::listLabel) and button words, as the server renders them: a session
    // whose call never connected reads Start Training with no label; a started one Continue Training; after a result
    // Train Again.
    var STAGE_LABELS = { IN_PROGRESS: 'In Progress', AWAITING: 'Incomplete' };
    var OUTCOME_LABELS = { COMPLETED: 'Completed', CANCELLED: 'Cancelled' };
    function rowState(me, stage) {
        var row = me.form && me.form.closest('tr');
        if (!row) { return; }
        var label = row.querySelector('[data-aot-train-label]');
        var results = ((me.session && me.session.results) || 0) + (stage === 'COMPLETED' ? 1 : 0);
        if (label) { label.textContent = STAGE_LABELS[stage] ? 'Continue Training' : (stage !== 'READY' && results > 0 ? 'Train Again' : 'Start Training'); }
        var chip = row.querySelector('[data-aot-stage]');
        var text = STAGE_LABELS[stage] || OUTCOME_LABELS[stage];
        if (!text) { if (chip) { chip.parentNode.removeChild(chip); } return; }
        if (!chip) {
            chip = document.createElement('span');
            chip.setAttribute('data-aot-stage', '');
            me.form.parentNode.insertBefore(chip, me.form.nextSibling);
        }
        chip.className = 'aot-stage aot-stage--' + stage.toLowerCase();
        chip.textContent = text;
    }

    function completedView(me) {
        me.training = 'COMPLETED';
        rowState(me, 'COMPLETED');
        trainingStatus(me, 'Training Completed');
        orderStatus(me, 'Submitted and matched');
        callStatus(me, 'Ended');
        buttons(me, 'ended');
        setState(me, 'Training completed', 'done');
        show(me, 'blocked', false);
        show(me, 'done', true);
        me.ui.score.textContent = typeof me.score === 'number' ? 'Your score: ' + (Math.round(me.score * 10) / 10) + '%' : 'Your result is ready.';
        say(me, 'info', '');
        // The listing behind the panel shows the new score without a reload.
        var row = me.form.closest('tr');
        var cell = row ? row.querySelector('[data-aot-score]') : null;
        if (cell && typeof me.score === 'number') { cell.textContent = (Math.round(me.score * 10) / 10) + '%'; }
        presentResult(me);
    }

    /*
     * The result is saved and the call is over: open it in THIS tab (the floating window closes with the page).
     * At once when this tab is the one in front; otherwise the moment the trainee comes back to it. A page cannot
     * bring its own tab forward without a press, so the panel's View Result is the one action that does (see
     * its click handler). Once only.
     */
    function presentResult(me) {
        if (me.presented || !me.resultUrl) { return; }
        me.presented = true;
        var url = me.resultUrl;
        var go = function () { window.location.assign(url); };
        if (document.visibilityState === 'visible') {
            window.setTimeout(go, 1200); // a moment to read "Training completed"
            return;
        }
        document.addEventListener('visibilitychange', function shown() {
            if (document.visibilityState !== 'visible') { return; }
            document.removeEventListener('visibilitychange', shown);
            go();
        });
    }

    function closed(me) {
        if (me.call) { hangUp(me, '', 'panel_closed'); }
        stopPolling(me);
        if (panel === me) { panel = null; }
        // The row stays compact: its button already reads Resume Training, which brings the panel back for the
        // SAME training (no new session, no new call); a window that will not open falls back to the training page.
        note(me.form, '');
    }

    /* ---- recovery: Resume Training on an open panel shows it again (no second session or call) --------- */

    function focusPanel() {
        if (panel && panel.pip && !panel.pip.closed) {
            try { panel.pip.focus(); } catch (e) { /* the browser may refuse */ }
        }
    }

    // Leaving the listing ends the call cleanly: no microphone or paid connection is left open.
    window.addEventListener('pagehide', function () {
        if (panel && panel.call) { hangUp(panel, '', 'page_closed'); }
    });
    window.addEventListener('beforeunload', function (e) {
        if (panel && panel.call) { e.preventDefault(); e.returnValue = ''; }
    });
}());
