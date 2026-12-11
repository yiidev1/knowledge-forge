/**
 * AI Order Training — the AI customer call.
 *
 * WebRTC to OpenAI Realtime: the browser sends its offer to THIS server, which configures the session,
 * talks to OpenAI with its own key and returns only the answer — no credential and no order reaches the
 * page. A training whose AI provider is Google Gemini reaches Gemini Live over a WebSocket instead
 * (AotVoice.gemini in voice.js, with a short-lived locked token from this server), delivering the same events. The customer learns each item from the `next_order_item` tool, answered by the server one item
 * at a time, and may hang up only when the server agrees the whole order has been given.
 *
 * Every value is written with textContent; every address comes from the page.
 */
(function () {
    'use strict';

    var root = document.querySelector('[data-aot-session]');
    if (!root) {
        return;
    }

    var urls = JSON.parse(root.getAttribute('data-urls') || '{}');
    var limits = JSON.parse(root.getAttribute('data-limits') || '{}');
    // The attempt's own AI provider (the server decides): only its transport differs.
    var provider = JSON.parse(root.getAttribute('data-provider') || '{}');
    var $ = function (s) { return root.querySelector(s); };
    var call = null;
    var lastCall = null; // this page's previous call number (a new call replaces it)
    /*
     * The employee asking the customer to hold on ("one moment", "give me a second", "let me find it", "I'm typing
     * it in"): data entry takes time, so the silence before "are you still there?" grows to the server's
     * silenceWaitSeconds (2026-12-10). Read from the employee's own words as they are transcribed; their next words
     * decide again. Nothing else depends on it — no reply is triggered or held back by it.
     */
    var HOLD_ON = /\b(?:one|a|just a|give me a|gimme a) (?:moment|sec|second|minute|min)\b|\b(?:hold|hang) on\b|\bplease hold\b|\bhold please\b|\bbear with me\b|\blet me (?:check|find|see|look|search|get|enter|type|put|pull)\b|\b(?:i'?m|i am) (?:typing|entering|putting|looking|searching|checking)\b/i;
    function holdOn(text) { return HOLD_ON.test(String(text || '')); }

    function token() {
        var f = root.querySelector('input[name="_csrf"]');
        return f ? f.value : '';
    }

    function post(url, fields, keepalive) {
        var body = new FormData();
        Object.keys(fields || {}).forEach(function (k) { body.append(k, fields[k]); });
        return window.fetch(url, {
            method: 'POST', body: body, credentials: 'same-origin', keepalive: !!keepalive,
            headers: { Accept: 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF-Token': token() }
        }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) { return { ok: r.ok, status: r.status, data: d || {} }; });
        });
    }

    function show(el, text) {
        if (!el) { return; }
        el.textContent = text || '';
        el.hidden = !text;
    }

    /*
     * Arrived here because the floating AI Customer panel could not be used (set by call-panel.js on the
     * listing, in this same tab, and read once): say why, instead of leaving the trainee guessing.
     */
    (function explainFallback() {
        var reason = null;
        try {
            reason = window.sessionStorage.getItem('aot-panel-fallback');
            window.sessionStorage.removeItem('aot-panel-fallback');
        } catch (e) { reason = null; }
        var here = window.location.protocol + '//' + window.location.host;
        var why = {
            insecure: 'The floating AI Customer panel needs a secure address — https://…, or http://localhost / http://<name>.localhost on this computer. ' + here + ' is plain HTTP, so your training continues on this page: start the call here, then press Open Practice Order. The call keeps running in this tab.',
            unsupported: 'This browser cannot open the floating AI Customer panel (it needs a current Chrome or Edge on a computer), so your training continues on this page: start the call here, then press Open Practice Order.',
            microphone: 'The microphone is not allowed for this site, so the floating panel was not opened. Allow the microphone (the icon at the left of the address bar), then start the call on this page.',
            'no-microphone': 'No usable microphone was found, so the floating panel was not opened. Connect a microphone, then start the call on this page.',
            window: 'The floating AI Customer panel did not appear, so your training continues on this page: start the call here, then press Open Practice Order. The call keeps running in this tab.',
        }[reason || ''];
        if (why) { show($('[data-session-note]'), why); }
    }());

    function setState(text, mode) {
        $('[data-call-state]').textContent = text;
        $('[data-call-fab]').textContent = text;
        root.setAttribute('data-call-mode', mode || '');
    }

    function buttons(phase) {
        var live = phase === 'live';
        $('[data-call-start]').disabled = phase !== 'idle';
        $('[data-call-start]').textContent = phase === 'connecting' ? 'Connecting…' : (call === null && root.getAttribute('data-called') ? '📞 Call Again' : '📞 Start Call');
        $('[data-call-mute]').disabled = !live;
        $('[data-call-end]').disabled = !live && phase !== 'connecting';
    }

    /*
     * The conversation, as chat bubbles: the customer on the left, the trainee on the right.
     *
     * A bubble is placed when its turn BEGINS (the trainee's speech is committed; the customer's reply
     * is added) and filled in when its words arrive. Speech recognition often finishes after the
     * customer has already started answering, so placing bubbles on arrival would put them out of
     * order. `call.transcript` keeps the same order, and only filled lines are saved.
     */
    function bubble(role, id) {
        if (!call) { return null; }
        if (id && call.slots[id]) { return call.slots[id]; }
        var entry = { role: role, text: '' };
        call.transcript.push(entry);
        var li = document.createElement('li');
        li.className = 'aot-msg aot-msg--' + role + ' is-pending';
        var box = document.createElement('div');
        box.className = 'aot-msg__bubble';
        var who = document.createElement('span');
        who.className = 'aot-msg__who';
        who.textContent = role === 'customer' ? 'Customer' : 'You';
        var text = document.createElement('span');
        text.className = 'aot-msg__text';
        text.textContent = '…';
        box.appendChild(who);
        box.appendChild(text);
        li.appendChild(box);
        var list = $('[data-call-transcript]');
        var follow = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
        list.appendChild(li);
        if (follow) { list.scrollTop = list.scrollHeight; }
        var slot = { entry: entry, li: li, text: text };
        if (id) { call.slots[id] = slot; }
        return slot;
    }

    function line(role, text, id) {
        text = (text || '').trim();
        var slot = bubble(role, id);
        if (!slot) { return; }
        if (!text) {
            drop(slot);
            return;
        }
        slot.entry.text = text;
        slot.text.textContent = text;
        slot.li.classList.remove('is-pending');
        var list = $('[data-call-transcript]');
        if (list.scrollHeight - list.scrollTop - list.clientHeight < 160) { list.scrollTop = list.scrollHeight; }
    }

    function drop(slot) {
        if (slot.li.parentNode) { slot.li.parentNode.removeChild(slot.li); }
        if (call) {
            var i = call.transcript.indexOf(slot.entry);
            if (i >= 0) { call.transcript.splice(i, 1); }
        }
    }

    function analyser(stream) {
        try {
            var ctx = new (window.AudioContext || window.webkitAudioContext)();
            var a = ctx.createAnalyser();
            a.fftSize = 256;
            ctx.createMediaStreamSource(stream).connect(a);
            return { ctx: ctx, node: a, data: new Uint8Array(a.frequencyBinCount) };
        } catch (e) {
            return null;
        }
    }

    function draw() {
        var c = $('[data-call-wave]');
        var g = c.getContext('2d');
        g.clearRect(0, 0, c.width, c.height);
        var m = call && (call.aiSpeaking ? call.aiMeter : call.micMeter);
        var bars = 32;
        for (var i = 0; i < bars; i++) {
            var v = 0.08;
            if (m) {
                m.node.getByteFrequencyData(m.data);
                v = Math.max(0.08, m.data[Math.floor(i * m.data.length / bars / 1.6)] / 255);
            }
            var h = Math.max(3, v * c.height);
            g.fillStyle = call && call.aiSpeaking ? '#22c55e' : '#6366f1';
            g.globalAlpha = call ? 0.9 : 0.35;
            g.fillRect(i * (c.width / bars) + 2, (c.height - h) / 2, c.width / bars - 4, h);
        }
        if (call) { window.requestAnimationFrame(draw); }
    }

    function tick() {
        if (!call || !call.connectedAt) { return; }
        var s = Math.floor((Date.now() - call.connectedAt) / 1000);
        $('[data-call-timer]').textContent = String(Math.floor(s / 60)).padStart(2, '0') + ':' + String(s % 60).padStart(2, '0');
        if (s >= limits.maxCallSeconds) {
            hangUp('The call reached its time limit. Please submit your practice order and finish training.', 'time_limit');
            return;
        }
        var idle = (Date.now() - call.lastActivity) / 1000;
        // After "one moment" / "let me check", a longer wait before checking in (see HOLD_ON).
        var askAfter = call.askedToWait ? (limits.silenceWaitSeconds || limits.silenceAskSeconds) : limits.silenceAskSeconds;
        if (!call.userSpeaking && !call.aiSpeaking && !call.responding && !call.ending) {
            if (!call.askedIfThere && idle >= askAfter) {
                call.askedIfThere = true;
                send({ type: 'response.create', response: { instructions: 'The employee has gone quiet. Briefly ask if they are still there. Do not order anything new in this reply.', tool_choice: 'none' } });
            } else if (call.askedIfThere && idle >= askAfter + limits.silenceEndSeconds) {
                hangUp('Nobody answered, so the customer hung up. You can call again.', 'silence');
            }
        }
    }

    function send(event) {
        if (call && call.transport) { call.transport.send(event); return; }
        if (call && call.dc && call.dc.readyState === 'open') {
            call.dc.send(JSON.stringify(event));
        }
    }

    function activity() {
        if (call) {
            call.lastActivity = Date.now();
            call.askedIfThere = false;
        }
    }

    function onEvent(e) {
        if (!call) { return; }
        if (call.metrics) { call.metrics.event(e); }
        switch (e.type) {
            case 'input_audio_buffer.speech_started':
                if (call.closing) { break; }
                call.userSpeaking = true;
                call.heardEmployee = true;
                call.employeeSpokeAt = Date.now();
                activity();
                setState('Listening…', 'listening');
                if (call.typingCall && call.answerTyping) { call.answerTyping(); }
                if (call.ending) {
                    // The trainee is still talking: the customer stays on the line.
                    window.clearTimeout(call.endTimer);
                    call.ending = false;
                }
                break;
            case 'input_audio_buffer.speech_stopped':
                call.userSpeaking = false;
                activity();
                setState('Thinking…', 'thinking');
                break;
            case 'response.created':
                if (call.closing) { maybeEnd(); break; }
                call.responding = true;
                break;
            case 'output_audio_buffer.started':
                if (call.closing && Date.now() - call.closingAt > 50 && !call.aiSpeaking) { hangUp('Call completed. Please submit your practice order and finish training.', call.endReason || 'order_complete'); return; }
                call.aiSpeaking = true;
                setState('Speaking…', 'speaking');
                break;
            case 'output_audio_buffer.stopped':
            case 'output_audio_buffer.cleared':
                call.aiSpeaking = false;
                activity();
                setState('Listening…', 'listening');
                maybeEnd();
                break;
            case 'response.done':
                call.responding = false;
                activity();
                ((e.response && e.response.output) || []).forEach(function (item) {
                    if (item.type === 'function_call') { tool(item); }
                });
                maybeEnd();
                break;
            case 'input_audio_buffer.committed':
                bubble('agent', e.item_id);
                break;
            case 'conversation.item.input_audio_transcription.completed':
                line('agent', e.transcript, e.item_id);
                call.askedToWait = holdOn(e.transcript);
                break;
            case 'conversation.item.input_audio_transcription.failed':
                if (call.slots[e.item_id]) { drop(call.slots[e.item_id]); }
                break;
            case 'response.output_item.added':
                if (e.item && e.item.type === 'message') { bubble('customer', e.item.id); }
                break;
            case 'response.output_audio_transcript.done':
                line('customer', e.transcript, e.item_id);
                break;
            default:
                break;
        }
    }

    function tool(item) {
        var args = {};
        try { args = JSON.parse(item.arguments || '{}'); } catch (err) { args = {}; }
        // A delivery address given in parts: this page gives the employee time to type (see call-panel.js).
        if (item.name === 'wait_for_typing') { typingPause(item); return; }
        var fields = { name: item.name, reason: args.reason || '' };
        // Gemini's read-back check: what the employee read back, for the server to compare with the order.
        if (item.name === 'check_read_back') { fields.args = item.arguments || '{}'; }
        // A hang-up is judged by the conversation (as on the floating panel, see call-panel.js endContext): what the
        // customer said, the employee's latest words (waited for, at most 3 s, while still being transcribed) and
        // whether this request answers the one check the customer was given.
        var c0 = call;
        var asked = Date.now();
        (function ready() {
            if (item.name !== 'end_call') { ask(); return; }
            if (call !== c0) { return; }
            var said = [];
            var heard = '';
            var pending = false;
            c0.transcript.forEach(function (l) {
                if (l.role === 'customer') { if (l.text) { said.push(l.text); } return; }
                pending = l.text === '';
                if (l.text) { heard = l.text; }
            });
            if (pending && Date.now() - asked < 3000) { window.setTimeout(ready, 150); return; }
            fields.said = JSON.stringify(said.slice(-80));
            fields.heard = heard.slice(-500);
            fields.checked = c0.refusedAt && (c0.employeeSpokeAt || 0) <= c0.refusedAt ? '1' : '';
            ask();
        })();
        function ask() {
        post(urls.tool, fields).then(function (r) {
            if (!call) { return; }
            if (!r.ok && call.metrics) { call.metrics.toolFailed(); }
            var output = (r.data && r.data.output) || { ok: false };
            send({ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: item.call_id, output: JSON.stringify(output) } });
            // A failed request after a goodbye ends the call too: prompting again only repeats the goodbye.
            if (item.name === 'end_call' && (r.data.allow || !r.ok)) {
                // The server agrees the order is complete: hang up once the goodbye has been heard.
                call.ending = true;
                call.endReason = args.reason === 'employee_asked' ? 'employee_asked' : 'order_complete';
                call.endDeadline = Date.now() + 15000;
                // The customer's goodbye is its last word (as on the floating panel): nothing the employee says
                // reaches the AI any more. The server has judged the hang-up by the conversation (both providers).
                closing();
                return;
            }
            if (item.name === 'end_call' && output.call_continues === true) {
                // Refused before the Practice Order is in (the server's rule, 2026-12-10): the call goes on and the
                // customer says what it still needs — once per employee turn, so nothing loops (see call-panel.js).
                if (call.refusedAt && (call.employeeSpokeAt || 0) <= call.refusedAt) { return; }
                call.refusedAt = Date.now();
                send(provider.id === 'gemini'
                    ? { type: 'response.create', response: { instructions: String(output.message || '') } }
                    : { type: 'response.create' });
                return;
            }
            send({ type: 'response.create' });
        });
        }
    }

    /* One part of a delivery address given, more to come: answer once the employee has had time to type (call-panel.js). */
    function typingPause(item) {
        if (!call) { return; }
        var c = call;
        var started = Date.now();
        var pause = Math.max(0, Number(limits.typingPauseMs) || 0);
        window.clearTimeout(c.typingTimer);
        c.typingCall = item.call_id;
        function answer(goOn, note) {
            if (call !== c || c.typingCall !== item.call_id) { return; }
            c.typingCall = null;
            window.clearTimeout(c.typingTimer);
            send({ type: 'conversation.item.create', item: { type: 'function_call_output', call_id: item.call_id, output: JSON.stringify({ ok: true, go_on: goOn, note: note }) } });
            if (goOn && provider.id !== 'gemini') { send({ type: 'response.create' }); }
        }
        c.answerTyping = function () { answer(false, 'The employee is talking: listen and answer them.'); };
        (function check() {
            if (call !== c || c.typingCall !== item.call_id) { return; }
            if (c.closing || c.ending) {
                if (provider.id === 'gemini') { c.typingCall = null; } else { answer(false, 'The call is ending.'); }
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

    /* After the customer's last words (see call-panel.js closing()): the microphone stops reaching the AI. */
    function closing() {
        if (!call || call.closing) { return; }
        call.closing = true;
        call.closingAt = Date.now();
        call.responding = false;
        if (call.mic) { call.mic.getAudioTracks().forEach(function (t) { t.enabled = false; }); }
        send({ type: 'input_audio_buffer.clear' });
        maybeEnd();
    }

    function maybeEnd() {
        if (!call || !call.ending) { return; }
        window.clearTimeout(call.endTimer);
        if ((call.aiSpeaking || (call.responding && !call.closing)) && Date.now() < call.endDeadline) {
            call.endTimer = window.setTimeout(maybeEnd, 400);
            return;
        }
        call.endTimer = window.setTimeout(function () {
            if (call && call.ending) {
                hangUp('Call completed. Please submit your practice order and finish training.', call.endReason || 'order_complete');
            }
        }, 900);
    }

    /*
     * The microphone, asked for the way Meet or WhatsApp Web ask: the browser's own prompt appears on
     * Start Call, and Allow continues straight into the call. Only when the browser actually refuses
     * does the page explain — with the reason the browser gave, not one message for everything.
     */
    var BLOCKED_HELP = 'Microphone access is blocked for this site. Click the icon to the left of the address bar, '
        + 'set Microphone to "Allow", then press Start Call again.';

    function micPolicyAllows() {
        var policy = document.permissionsPolicy || document.featurePolicy;
        try {
            return !policy || typeof policy.allowsFeature !== 'function' || policy.allowsFeature('microphone');
        } catch (e) {
            return true;
        }
    }

    function micPermission() {
        if (!navigator.permissions || !navigator.permissions.query) { return Promise.resolve('unknown'); }
        return navigator.permissions.query({ name: 'microphone' }).then(function (status) {
            if (!micPermission.watching) {
                micPermission.watching = true;
                // Allowed again in the site settings: clear the explanation, the next press just works.
                status.onchange = function () {
                    if (status.state === 'granted' && !call) {
                        show($('[data-call-error]'), '');
                        show($('[data-call-info]'), 'Microphone allowed. Press Start Call.');
                    }
                };
            }
            return status.state;
        }, function () { return 'unknown'; });
    }

    function openMicrophone() {
        var wanted = { audio: { echoCancellation: true, noiseSuppression: true, autoGainControl: true } };
        return navigator.mediaDevices.getUserMedia(wanted).catch(function (err) {
            // A device that cannot meet the processing constraints still records with the defaults.
            if (err && (err.name === 'OverconstrainedError' || err.name === 'ConstraintNotSatisfiedError')) {
                return navigator.mediaDevices.getUserMedia({ audio: true });
            }
            throw err;
        }).catch(function (err) {
            return micPermission().then(function (state) {
                var name = (err && err.name) || 'Error';
                var message;
                if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
                    message = !micPolicyAllows()
                        ? 'This page is not allowed to use the microphone (the site\'s Permissions-Policy blocks it). Please tell your administrator.'
                        : (state === 'denied' ? BLOCKED_HELP : 'The microphone was not allowed. Press Start Call again and choose "Allow" when the browser asks.');
                } else if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
                    message = 'No microphone was found. Connect a microphone or headset, then press Start Call again.';
                } else if (name === 'NotReadableError' || name === 'TrackStartError') {
                    message = 'The microphone is being used by another app (for example a video call). Close it, then press Start Call again.';
                } else if (name === 'SecurityError') {
                    message = 'The microphone needs a secure (https) page.';
                } else {
                    message = 'The microphone could not start (' + name + '). Press Start Call again.';
                }
                var wrapped = new Error(message);
                wrapped.micError = true;
                throw wrapped;
            });
        });
    }

    function startCall() {
        if (call) { return; }
        show($('[data-call-error]'), '');
        show($('[data-call-info]'), '');
        if (!window.isSecureContext || !navigator.mediaDevices || !window.RTCPeerConnection) {
            show($('[data-call-error]'), 'The microphone needs a secure connection. Open this page over HTTPS (or on localhost) and try again.');
            return;
        }
        call = { transcript: [], slots: {}, lastActivity: Date.now(), aiSpeaking: false, userSpeaking: false, responding: false };
        var me = call;
        buttons('connecting');
        setState('Connecting…', 'connecting');
        if (!micPolicyAllows()) {
            call = null;
            buttons('idle');
            setState('Not connected', '');
            show($('[data-call-error]'), 'This page is not allowed to use the microphone (the site\'s Permissions-Policy blocks it). Please tell your administrator.');
            return;
        }
        if (window.AotVoice) {
            me.metrics = window.AotVoice.metrics({
                micLevel: function () { return window.AotVoice.rms(me.micMeter); },
                aiLevel: function () { return window.AotVoice.rms(me.aiMeter); },
                timers: window,
            });
        }
        openMicrophone().then(function (mic) {
            me.mic = mic;
            if (call !== me) { mic.getTracks().forEach(function (t) { t.stop(); }); return null; }
            me.micMeter = analyser(mic);
            if (provider.id === 'gemini') { return startGemini(me, mic); }
            var pc = new RTCPeerConnection();
            me.pc = pc;
            me.audio = new Audio();
            me.audio.autoplay = true;
            pc.ontrack = function (ev) {
                me.audio.srcObject = ev.streams[0];
                me.remoteStream = ev.streams[0];
                if (me.connectedAt && !me.recorder) { startRecording(me); }
                me.aiMeter = analyser(ev.streams[0]);
                var p = me.audio.play();
                if (p && p.catch) { p.catch(function () { show($('[data-call-info]'), 'Click anywhere on the page to hear the customer.'); }); }
            };
            mic.getAudioTracks().forEach(function (t) { pc.addTrack(t, mic); });
            var dc = pc.createDataChannel('oai-events');
            me.dc = dc;
            dc.addEventListener('open', function () { opened(me); });
            dc.addEventListener('message', function (m) { try { onEvent(JSON.parse(m.data)); } catch (err) { /* not ours */ } });
            pc.addEventListener('connectionstatechange', function () {
                if (pc.connectionState === 'failed') {
                    hangUp('The call dropped. Press Call Again — the customer calls back.', 'lost');
                }
            });
            return pc.createOffer().then(function (offer) {
                return pc.setLocalDescription(offer).then(function () {
                    var headers = { 'Content-Type': 'application/sdp', 'X-CSRF-Token': token(), 'X-Requested-With': 'fetch' };
                    if (lastCall) { headers['X-Replaces-Call'] = String(lastCall); }
                    return window.fetch(urls.connect, { method: 'POST', body: offer.sdp, credentials: 'same-origin', headers: headers });
                });
            }).then(function (r) {
                if (!r.ok) {
                    return r.json().catch(function () { return {}; }).then(function (d) { throw new Error(d.error || 'The call could not start.'); });
                }
                me.callNo = Number(r.headers.get('X-Call')) || null;
                me.recording = r.headers.get('X-Recording') === '1';
                lastCall = me.callNo;
                return r.text();
            }).then(function (sdp) {
                if (call === me) { return pc.setRemoteDescription({ type: 'answer', sdp: sdp }); }
                return null;
            });
        }).catch(function (err) {
            hangUp((err && err.message) || 'The call could not start.', 'failed');
        });
    }

    /* The line is open (OpenAI's data channel, or Gemini's session set up): the same start for every provider. */
    function opened(me) {
        if (call !== me) { return; }
        me.connectedAt = Date.now();
        if (me.metrics) { me.metrics.connected(); }
        me.timer = window.setInterval(tick, 1000);
        // The live call's heartbeat (see call-panel.js): a call that stops beating is closed by the server.
        me.beat = window.setInterval(function () {
            if (call !== me || !me.callNo || !urls.heartbeat) { return; }
            post(urls.heartbeat, { call: me.callNo, transcript: JSON.stringify(me.transcript.filter(function (l) { return l.text !== ''; })) })
                .then(function (r) { if (r.status === 409 && call === me) { hangUp('This call continued in another window.', 'superseded'); } }, function () { /* next beat */ });
        }, Math.max(3, Number(limits.heartbeatSeconds) || 20) * 1000);
        root.setAttribute('data-called', '1');
        startRecording(me);
        buttons('live');
        // Like a real call, the employee speaks first; after a few silent seconds the customer says only "Hello?".
        setState('Ready for conversation', 'listening');
        activity();
        me.helloTimer = window.setTimeout(function () {
            if (call !== me || me.heardEmployee || me.responding || me.aiSpeaking || me.ending) { return; }
            send({ type: 'response.create', response: { instructions: 'The employee picked up the phone but has not said anything yet. Say only a short, natural "Hello?" and nothing else — nothing about your order.', tool_choice: 'none' } });
        }, 6000);
        window.requestAnimationFrame(draw);
    }

    /* Google Gemini Live (see call-panel.js): a locked short-lived token from this server, then voice.js. */
    function startGemini(me, mic) {
        if (!window.AotVoice || !window.WebSocket || !window.AudioWorkletNode) {
            throw new Error('This browser cannot run the Google Gemini call (it needs a current Chrome or Edge).');
        }
        var headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': token(), 'X-Requested-With': 'fetch', Accept: 'application/json' };
        if (lastCall) { headers['X-Replaces-Call'] = String(lastCall); }
        return window.fetch(urls.connect, { method: 'POST', body: '{}', credentials: 'same-origin', headers: headers }).then(function (r) {
            return r.json().catch(function () { return {}; }).then(function (d) {
                if (!r.ok) { throw new Error(d.error || 'The call could not start.'); }
                me.callNo = Number(r.headers.get('X-Call')) || null;
                me.recording = r.headers.get('X-Recording') === '1';
                lastCall = me.callNo;
                return d;
            });
        }).then(function (cfg) {
            if (call !== me) { return; }
            if (typeof cfg.url !== 'string' || !/^wss?:\/\//.test(cfg.url)) { throw new Error('The call could not start.'); }
            me.transport = window.AotVoice.gemini({
                url: cfg.url,
                model: cfg.model,
                mic: mic,
                volume: 1,
                outputRate: cfg.outputRate || 24000,
                toolScheduling: !!cfg.toolScheduling,
                onOpen: function () { opened(me); },
                onEvent: function (e) { if (call === me) { onEvent(e); } },
                onClose: function (reason, message) { if (call === me) { hangUp(message, reason); } },
            });
            me.aiMeter = analyser(me.transport.outputStream);
        });
    }

    /* Training call recording, as on the floating panel (see call-panel.js startRecording): both sides, from the line opening. */
    function startRecording(me) {
        if (me.recorder || !me.recording || !urls.recording || !window.AotVoice || !window.AotVoice.recorder) { return; }
        var ai = me.transport ? (me.transport.recordStream || me.transport.outputStream) : me.remoteStream;
        if (!ai || !me.mic) { return; }
        try {
            me.recorder = window.AotVoice.recorder({ mic: me.mic, ai: ai, url: urls.recording, finishUrl: urls.recordingFinish, call: me.callNo, token: token() });
        } catch (e) {
            me.recorder = null;
        }
        var notice = $('[data-call-recording]');
        if (me.recorder && notice) { notice.hidden = false; }
    }

    function hangUp(message, reason) {
        var me = call;
        if (!me) { return; }
        call = null;
        if (me.recorder) {
            try { me.recorder.stop(['lost', 'failed', 'superseded'].indexOf(reason) < 0, me.connectedAt ? (Date.now() - me.connectedAt) / 1000 : 0); } catch (e) { /* never the call's problem */ }
            me.recorder = null;
        }
        var notice = $('[data-call-recording]');
        if (notice) { notice.hidden = true; }
        window.clearInterval(me.timer);
        window.clearInterval(me.beat);
        window.clearTimeout(me.endTimer);
        window.clearTimeout(me.helloTimer);
        window.clearTimeout(me.typingTimer);
        try { if (me.dc) { me.dc.close(); } } catch (e) { /* closed */ }
        try { if (me.pc) { me.pc.close(); } } catch (e) { /* closed */ }
        var providerStats = me.transport && me.transport.stats ? me.transport.stats() : null;
        if (me.transport) { me.transport.close(); }
        if (me.mic) { me.mic.getTracks().forEach(function (t) { t.stop(); }); }
        if (me.audio) { me.audio.srcObject = null; }
        Object.keys(me.slots).forEach(function (k) {
            var sl = me.slots[k];
            if (sl.entry.text === '' && sl.li.parentNode) { sl.li.parentNode.removeChild(sl.li); }
        });
        [me.micMeter, me.aiMeter].forEach(function (m) { if (m && m.ctx) { m.ctx.close(); } });
        if (me.connectedAt) {
            post(urls.callDone, {
                call: me.callNo || '',
                seconds: Math.round((Date.now() - me.connectedAt) / 1000),
                reason: reason,
                transcript: JSON.stringify(me.transcript.filter(function (l) { return l.text !== ''; })),
                metrics: me.metrics ? JSON.stringify(me.metrics.summary(providerStats)) : ''
            }, true);
        } else if (me.metrics) {
            me.metrics.summary(null); // stops its timer
        }
        buttons('idle');
        setState(reason === 'failed' ? 'Not connected' : 'Call ended', '');
        draw();
        if (reason === 'failed' || reason === 'lost') {
            show($('[data-call-error]'), message);
        } else {
            show($('[data-call-info]'), message);
        }
    }

    $('[data-call-start]').addEventListener('click', startCall);
    $('[data-call-end]').addEventListener('click', function () {
        hangUp('You ended the call. Press Call Again to talk to the customer again.', 'manual');
    });
    $('[data-call-mute]').addEventListener('click', function () {
        if (!call || !call.mic) { return; }
        call.muted = !call.muted;
        call.mic.getAudioTracks().forEach(function (t) { t.enabled = !call.muted; });
        this.textContent = call.muted ? '🔇' : '🎤';
        this.setAttribute('aria-label', call.muted ? 'Unmute microphone' : 'Mute microphone');
    });
    $('[data-call-transcript-toggle]').addEventListener('click', function () {
        var list = $('[data-call-transcript]');
        list.hidden = !list.hidden;
        this.setAttribute('aria-expanded', list.hidden ? 'false' : 'true');
        this.textContent = list.hidden ? 'Show conversation' : 'Hide conversation';
    });
    $('[data-call-min]').addEventListener('click', function () {
        $('[data-call]').hidden = true;
        $('[data-call-restore]').hidden = false;
    });
    $('[data-call-restore]').addEventListener('click', function () {
        $('[data-call]').hidden = false;
        this.hidden = true;
    });

    // Open Practice Order: the tab is opened inside the click (or it is a blocked popup), its link back
    // to this page is cut, and only an https address from the server is followed.
    $('[data-session-practice]').addEventListener('click', function () {
        var btn = this;
        var tab = window.open('about:blank', '_blank');
        if (tab) { try { tab.opener = null; } catch (e) { /* read-only */ } }
        btn.disabled = true;
        post(urls.practice, {}).then(function (r) {
            btn.disabled = false;
            var url = r.data.url;
            if (!r.ok || typeof url !== 'string' || url.indexOf('https://') !== 0) {
                if (tab) { tab.close(); }
                show($('[data-session-note]'), r.data.error || 'The Practice Order could not be opened. Try again.');
                return;
            }
            if (tab) { tab.location.replace(url); return; }
            var link = $('[data-practice-link]');
            link.href = url;
            $('[data-practice-blocked]').hidden = false;
        }).catch(function () {
            btn.disabled = false;
            if (tab) { tab.close(); }
        });
    });

    /*
     * Finish Training: one press is one request. The server runs the existing demo-order import once,
     * looks for the Practice Order linked to this practice, and scores it once. Nothing re-checks by
     * itself — when the order has not arrived yet, the trainee presses Finish Training again.
     */
    $('[data-session-finish]').addEventListener('click', function () {
        var btn = this;
        if (call && !window.confirm('The call is still running. End it and finish training?')) { return; }
        if (call) { hangUp('', 'finish'); }
        btn.disabled = true;
        btn.textContent = 'Checking your Practice Order…';
        post(urls.finish, {}).then(function (r) {
            btn.disabled = false;
            btn.textContent = '🏁 Finish Training';
            if (r.data.status === 'COMPLETED' && r.data.url) {
                btn.disabled = true;
                btn.textContent = 'Opening your result…';
                window.location.assign(r.data.url);
                return;
            }
            if (r.data.status) { $('[data-session-status]').textContent = r.data.status === 'AWAITING' ? 'Awaiting Practice Order' : 'In progress'; }
            var again = r.data.status === 'AWAITING' && r.data.reason === 'not_arrived' ? ' Wait a moment, then press Finish Training again.' : '';
            show($('[data-session-note]'), (r.data.message || r.data.error || 'Training could not be finished. Try again.') + again);
        }).catch(function () {
            btn.disabled = false;
            btn.textContent = '🏁 Finish Training';
            show($('[data-session-note]'), 'Could not reach Knowledge Forge. Check the connection and press Finish Training again.');
        });
    });

    $('[data-session-cancel]').addEventListener('click', function () {
        if (!window.confirm('Cancel this training? It will not be scored.')) { return; }
        if (call) { hangUp('', 'cancelled'); }
        post(urls.cancel, {}).then(function (r) {
            window.location.assign((r.data && r.data.url) || urls.back);
        });
    });

    // Leaving the page ends the call cleanly: no microphone or paid connection is left open.
    window.addEventListener('pagehide', function () { if (call) { hangUp('', 'page_closed'); } });
    window.addEventListener('beforeunload', function (e) {
        if (call) { e.preventDefault(); e.returnValue = ''; }
    });

    buttons('idle');
    draw();
}());
