/**
 * AI Order Training — what the floating panel (call-panel.js) and the session page (session.js) share about
 * the AI customer's voice, beyond OpenAI's WebRTC call they each already make:
 *
 *  - AotVoice.gemini(options): Google Gemini Live over its WebSocket, with a short-lived locked token from
 *    this server (the server fixed the model, the voice, the customer's instructions and order — the page never
 *    sees them). Microphone → 16 kHz 16-bit PCM chunks; the customer's voice ← 24 kHz PCM, played gap-free and
 *    cut at once when the employee talks over it. The provider's own messages are turned into the SAME events
 *    the pages already handle for OpenAI (`input_audio_buffer.speech_started`, `response.created`,
 *    `output_audio_buffer.started` / `.stopped` / `.cleared`, transcripts, `response.done` with its function
 *    calls), so the training logic — turn taking, transcripts, `end_call`, the goodbye after a placed order,
 *    silence handling — is one implementation for every provider. The pages' two commands go the other way:
 *    a prompt (`response.create` with instructions) becomes a short "[Phone system: …]" note, and a tool
 *    result (`function_call_output`) becomes the Live API's tool response — once per call id.
 *
 *  - AotVoice.metrics(options): the call's measurements, the same definitions for every provider, from the
 *    REAL audio levels: connection time, and per answer the time from the employee's last spoken sound to the
 *    customer's first audible sound; plus turns, interruptions, tool calls, transcript lines and the token usage
 *    the provider itself reported. Sent once with the call-done request — nothing extra while the call runs.
 *
 * Message shapes follow the official Live API reference (aistudio.google.com/docs/live-api, checked 2026-12-09).
 * Every value is written by the pages with textContent; every address comes from the server.
 */
(function () {
    'use strict';

    var here = document.currentScript && document.currentScript.src ? document.currentScript.src.replace(/[^/]*$/, '') : '';
    var WORKLET_URL = here + 'voice-pcm-worklet.js';

    function base64FromBytes(bytes) {
        var s = '';
        for (var i = 0; i < bytes.length; i += 0x8000) {
            s += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
        }
        return window.btoa(s);
    }

    function bytesFromBase64(b64) {
        var bin = window.atob(b64);
        var out = new Uint8Array(bin.length);
        for (var i = 0; i < bin.length; i++) { out[i] = bin.charCodeAt(i); }
        return out;
    }

    /* The root-mean-square level of an analyser holder ({node}), 0 when there is none. */
    function rms(meter) {
        if (!meter || !meter.node) { return 0; }
        if (!meter.rmsBuf) { meter.rmsBuf = new Float32Array(meter.node.fftSize); }
        meter.node.getFloatTimeDomainData(meter.rmsBuf);
        var sum = 0;
        for (var i = 0; i < meter.rmsBuf.length; i++) { sum += meter.rmsBuf[i] * meter.rmsBuf[i]; }
        return Math.sqrt(sum / meter.rmsBuf.length);
    }

    /*
     * AotVoice.recorder(options): records one training call for later review — the employee's microphone AND the AI
     * customer's voice, taken from the call's own streams (never the speakers, so no echo, no desktop sound and no
     * added delay), mixed into one Opus/WebM recording — and sends it to the server in parts as the call goes on
     * (every few seconds; a long call is never held in memory, a closed page loses at most the last part). Parts are
     * sent one at a time, in order, and retried; the server applies each once. Nothing here can disturb the call:
     * every failure is swallowed and only means a missing or partial recording.
     *
     * options: { mic: MediaStream, ai: MediaStream, url, finishUrl, call, token }
     * returns { stop(complete: boolean, seconds: number) } or null when this browser cannot record.
     */
    function recorder(o) {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        if (!window.MediaRecorder || !Ctx || !o || !o.mic || !o.ai || !o.url || !o.call) { return null; }
        var mime = ['audio/webm;codecs=opus', 'audio/webm'].filter(function (m) { return window.MediaRecorder.isTypeSupported(m); })[0];
        if (!mime) { return null; }
        var ctx = new Ctx();
        var dest = ctx.createMediaStreamDestination();
        [o.mic, o.ai].forEach(function (s) { try { ctx.createMediaStreamSource(s).connect(dest); } catch (e) { /* that side stays silent */ } });
        var rec;
        try { rec = new window.MediaRecorder(dest.stream, { mimeType: mime, audioBitsPerSecond: 32000 }); } catch (e) { try { ctx.close(); } catch (x) { /* closed */ } return null; }
        if (ctx.state === 'suspended') { ctx.resume().catch(function () { /* resumed by the call's own audio */ }); }
        var queue = [];
        var part = 0;
        var sending = false;
        var gaveUp = false;
        var ending = null;
        var closed = false;
        var tries = 0;
        var sep = o.url.indexOf('?') < 0 ? '?' : '&';

        function post(url, body, type, keepalive) {
            var headers = { Accept: 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF-Token': o.token || '' };
            if (type) { headers['Content-Type'] = type; }
            return window.fetch(url, { method: 'POST', body: body, credentials: 'same-origin', keepalive: !!keepalive, headers: headers })
                .then(function (r) { return r.json().catch(function () { return {}; }).then(function (d) { return { status: r.status, data: d || {} }; }); });
        }

        function finish() {
            if (closed || !ending) { return; }
            closed = true;
            var body = new window.FormData();
            body.append('call', String(o.call));
            body.append('complete', ending.complete && !gaveUp ? '1' : '0');
            body.append('seconds', String(Math.max(0, Math.round(ending.seconds || 0))));
            post(o.finishUrl, body, '', true).catch(function () { /* the server marks it partial later */ });
        }

        function pump() {
            if (sending) { return; }
            if (!queue.length || gaveUp) { if (ending && rec.state === 'inactive') { finish(); } return; }
            sending = true;
            var blob = queue[0];
            post(o.url + sep + 'call=' + o.call + '&part=' + part, blob, 'audio/webm', !!ending && blob.size < 60000).then(function (r) {
                sending = false;
                if (r.status === 200) {
                    tries = 0;
                    queue.shift();
                    part = Math.max(part + 1, Number(r.data.next) || 0);
                    pump();
                } else if (r.status >= 500) {
                    retry();
                } else {
                    // Not recorded, too large, already closed, or parts missing on the server: stop sending (what was
                    // saved stays; nothing is ever added out of order).
                    gaveUp = true;
                    pump();
                }
            }, retry);
        }

        // Offline or busy for a moment: the same part again (a few times, waiting longer each time), then keep what was sent.
        function retry() {
            sending = false;
            tries += 1;
            if (tries > 6) { gaveUp = true; pump(); return; }
            window.setTimeout(pump, Math.min(8000, 500 * Math.pow(2, tries)));
        }

        rec.ondataavailable = function (e) { if (e.data && e.data.size > 0) { queue.push(e.data); pump(); } };
        rec.onstop = function () { try { ctx.close(); } catch (e) { /* closed */ } pump(); };
        try { rec.start(5000); } catch (e) { try { ctx.close(); } catch (x) { /* closed */ } return null; }

        return {
            stop: function (complete, seconds) {
                if (ending) { return; }
                ending = { complete: !!complete, seconds: seconds };
                try { if (rec.state !== 'inactive') { rec.stop(); } else { pump(); } } catch (e) { pump(); }
            },
        };
    }

    /*
     * options: { url, model, mic (MediaStream), volume, outputRate, toolScheduling,
     *            onOpen(), onEvent(event), onClose(reason 'failed'|'lost', message) }
     */
    function gemini(o) {
        var Ctx = window.AudioContext || window.webkitAudioContext;
        var closed = false;
        var opened = false;
        var ws = null;
        var cap = null;
        var capNodes = [];
        var play = new Ctx();
        var gain = play.createGain();
        gain.gain.value = typeof o.volume === 'number' ? o.volume : 1;
        gain.connect(play.destination);
        var tap = play.createMediaStreamDestination();
        gain.connect(tap);
        // A training recording takes the customer's voice as the call carries it — before the volume, which only sets
        // what the trainee hears (see recordStream). Made on first use, so a call that is not recorded is unchanged.
        var raw = null;
        if (play.state === 'suspended') { play.resume().catch(function () { /* resumed on the next press */ }); }

        var sources = [];
        var nextAt = 0;
        var startTimer = null;
        var audible = false;
        var seq = 0;
        var resp = null;
        var lastResp = null;
        // A customer reply that wait_for_typing ended mid-turn (see onToolCall): its late words still belong to it.
        var pausedResp = null;
        var user = null;
        var lastUser = null;
        var seenCalls = {};
        var answeredCalls = {};
        var callNames = {};
        // Gemini reports usage per turn (the prompt grows with the context): the call's usage is the sum.
        var usageSum = null;
        var stats = { usageReports: 0, goAway: 0, closeCode: null, closeReason: '' };

        function id(prefix) { seq += 1; return prefix + seq; }
        function emit(e) { if (!closed) { try { o.onEvent(e); } catch (err) { /* the page's own handler */ } } }
        function sendJson(m) { if (ws && ws.readyState === 1) { ws.send(JSON.stringify(m)); } }

        /* ---- the customer's voice ---- */
        function schedule(b64) {
            var bytes = bytesFromBase64(b64);
            var pcm = new Int16Array(bytes.buffer, bytes.byteOffset, Math.floor(bytes.byteLength / 2));
            if (pcm.length === 0) { return; }
            var buffer = play.createBuffer(1, pcm.length, o.outputRate || 24000);
            var data = buffer.getChannelData(0);
            for (var i = 0; i < pcm.length; i++) { data[i] = pcm[i] / 32768; }
            var src = play.createBufferSource();
            src.buffer = buffer;
            src.connect(gain);
            if (raw) { src.connect(raw); }
            var now = play.currentTime;
            var at = Math.max(now + 0.03, nextAt);
            src.start(at);
            nextAt = at + buffer.duration;
            sources.push(src);
            src.onended = function () {
                var k = sources.indexOf(src);
                if (k >= 0) { sources.splice(k, 1); }
                drained();
            };
            if (!audible && startTimer === null) {
                // "Speaking" begins when the first sound actually plays, not when the first bytes arrive.
                startTimer = window.setTimeout(function () {
                    startTimer = null;
                    if (!closed && sources.length > 0 && !audible) { audible = true; emit({ type: 'output_audio_buffer.started' }); }
                }, Math.max(0, (at - now) * 1000));
            }
        }

        function drained() {
            if (sources.length === 0 && resp === null && audible) {
                audible = false;
                emit({ type: 'output_audio_buffer.stopped' });
            }
        }

        function flush(silently) {
            if (startTimer !== null) { window.clearTimeout(startTimer); startTimer = null; }
            var had = audible || sources.length > 0;
            sources.splice(0).forEach(function (s) { try { s.onended = null; s.stop(); } catch (e) { /* already stopped */ } });
            nextAt = 0;
            if (had) {
                audible = false;
                if (!silently) { emit({ type: 'output_audio_buffer.cleared' }); }
            }
        }

        /* ---- the employee's turns ---- */
        function startUser() {
            if (user) {
                if (user.stopped) { user.stopped = false; emit({ type: 'input_audio_buffer.speech_started' }); }
                return user;
            }
            user = { id: id('emp_'), text: '', interim: '', stopped: false, shown: false };
            pausedResp = null;
            emit({ type: 'input_audio_buffer.speech_started' });
            emit({ type: 'input_audio_buffer.committed', item_id: user.id });
            return user;
        }

        function stopUser() {
            if (user && !user.stopped) { user.stopped = true; emit({ type: 'input_audio_buffer.speech_stopped' }); }
        }

        function showUser(u) {
            var text = (u.text || u.interim || '').trim();
            if (text === '') { return; }
            u.shown = true;
            emit({ type: 'conversation.item.input_audio_transcription.completed', item_id: u.id, transcript: text });
        }

        function closeUser() {
            if (!user) { return; }
            stopUser();
            var closing = user;
            lastUser = closing;
            lastUser.closedAt = Date.now();
            user = null;
            // Words can arrive after the customer has answered: a bubble still empty a little later is removed.
            window.setTimeout(function () {
                if (!closing.shown) { emit({ type: 'conversation.item.input_audio_transcription.failed', item_id: closing.id }); }
            }, 4500);
        }

        function inputText(text) {
            // Words of a turn the customer has already answered can arrive late: they still belong to it.
            var target = user || (lastUser && Date.now() - lastUser.closedAt < 4000 ? lastUser : null) || startUser();
            target.text += text;
            showUser(target);
        }

        function interimText(text) {
            var target = user || startUser();
            target.interim = text;
            if (!target.text) { showUser(target); }
        }

        /* ---- the customer's turns ---- */
        function startResp() {
            if (resp) { return resp; }
            if (pausedResp) { return pausedResp; }
            stopUser();
            resp = { id: id('cus_'), audio: false, text: '', calls: [], cancelled: false, announced: false };
            emit({ type: 'response.created', response: { id: resp.id } });
            return resp;
        }

        function announce(r) {
            if (!r.announced) { r.announced = true; emit({ type: 'response.output_item.added', item: { type: 'message', id: r.id } }); }
        }

        function finishResp() {
            var r = resp;
            pausedResp = null;
            if (r) {
                resp = null;
                lastResp = r;
                r.endedAt = Date.now();
                var output = [];
                if (r.audio || r.text !== '') { output.push({ type: 'message', id: r.id }); }
                r.calls.forEach(function (c) { output.push(c); });
                emit({ type: 'response.done', response: { id: r.id, status: r.cancelled ? 'cancelled' : 'completed', output: output } });
            }
            // The employee's turn is over once they stopped; one who is still talking (they cut in) keeps theirs open.
            if (user && user.stopped) { closeUser(); }
            drained();
        }

        function onToolCall(calls) {
            (calls || []).forEach(function (fc) {
                if (!fc || !fc.id || seenCalls[fc.id]) { return; } // one execution per call id
                seenCalls[fc.id] = true;
                callNames[fc.id] = String(fc.name || '');
                var item = { type: 'function_call', name: String(fc.name || ''), call_id: String(fc.id), arguments: JSON.stringify(fc.args || {}) };
                if (resp) {
                    resp.calls.push(item);
                    // wait_for_typing is BLOCKING: the model stops mid-turn until it is answered, so this turn would
                    // not complete — the address part said so far is the customer's reply now, and the page answers
                    // the call once it has been heard and the employee has had time to type.
                    if (item.name === 'wait_for_typing') { var said = resp; finishResp(); pausedResp = said; }
                    return;
                }
                // Arriving just after its turn: it belongs to the words the customer just said (a goodbye).
                var spoke = lastResp && (lastResp.audio || lastResp.text !== '') && Date.now() - lastResp.endedAt < 3000;
                emit({ type: 'response.done', response: { id: id('tool_'), status: 'completed', output: spoke ? [{ type: 'message', id: lastResp.id }, item] : [item] } });
            });
        }

        function onCancelledCalls(ids) {
            if (!resp || !ids) { return; }
            resp.calls = resp.calls.filter(function (c) { return ids.indexOf(c.call_id) < 0; });
        }

        function onMessage(m) {
            if (!m || typeof m !== 'object') { return; }
            if (m.setupComplete && !opened) { opened = true; startCapture(); }
            if (m.usageMetadata) { addUsage(m.usageMetadata); stats.usageReports += 1; }
            if (m.voiceActivity && m.voiceActivity.type === 'ACTIVITY_START') { startUser(); }
            if (m.voiceActivity && m.voiceActivity.type === 'ACTIVITY_END') { stopUser(); }
            var sc = m.serverContent;
            if (sc) {
                if (sc.interrupted) { flush(false); if (resp) { resp.cancelled = true; } }
                if (sc.inputTranscription && sc.inputTranscription.text) { inputText(String(sc.inputTranscription.text)); }
                if (sc.interimInputTranscription && sc.interimInputTranscription.text) { interimText(String(sc.interimInputTranscription.text)); }
                if (sc.modelTurn && sc.modelTurn.parts) {
                    sc.modelTurn.parts.forEach(function (p) {
                        var blob = p && p.inlineData;
                        if (!blob || !blob.data || p.thought || !/^audio\//.test(String(blob.mimeType || 'audio/pcm'))) { return; }
                        var r = startResp();
                        if (r.cancelled) { return; }
                        r.audio = true;
                        announce(r);
                        schedule(String(blob.data));
                    });
                }
                if (sc.outputTranscription && sc.outputTranscription.text) {
                    var r2 = startResp();
                    r2.text += String(sc.outputTranscription.text);
                    announce(r2);
                    emit({ type: 'response.output_audio_transcript.done', item_id: r2.id, transcript: r2.text.trim() });
                }
                if (sc.turnComplete) { finishResp(); }
            }
            if (m.toolCall) { onToolCall(m.toolCall.functionCalls); }
            if (m.toolCallCancellation) { onCancelledCalls(m.toolCallCancellation.ids); }
            if (m.goAway) { stats.goAway += 1; }
        }

        /* ---- the employee's microphone ---- */
        function startCapture() {
            try { cap = new Ctx({ sampleRate: 16000 }); } catch (e) { cap = new Ctx(); }
            var begin = function () {
                var source;
                try {
                    source = cap.createMediaStreamSource(o.mic);
                } catch (e) {
                    // A browser that cannot feed a 16 kHz context from the microphone: its own rate, declared.
                    try { cap.close(); } catch (x) { /* closed */ }
                    cap = new Ctx();
                    return cap.audioWorklet.addModule(WORKLET_URL).then(begin);
                }
                var rate = cap.sampleRate;
                var node = new window.AudioWorkletNode(cap, 'aot-pcm-capture', { processorOptions: { chunkSamples: Math.round(rate * 0.04) } });
                var mime = 'audio/pcm;rate=' + rate;
                node.port.onmessage = function (ev) {
                    if (!closed) { sendJson({ realtimeInput: { audio: { data: base64FromBytes(new Uint8Array(ev.data)), mimeType: mime } } }); }
                };
                var sink = cap.createGain();
                sink.gain.value = 0;
                source.connect(node);
                node.connect(sink);
                sink.connect(cap.destination);
                capNodes = [source, node, sink];
                if (cap.state === 'suspended') { cap.resume().catch(function () { /* resumed on the next press */ }); }
                if (!closed) { o.onOpen(); }
                return null;
            };
            cap.audioWorklet.addModule(WORKLET_URL).then(begin).catch(function () {
                if (closed) { return; }
                shut();
                closed = true;
                o.onClose('failed', 'The microphone could not be connected to the call.');
            });
        }

        function shut() {
            capNodes.forEach(function (n) { try { n.disconnect(); } catch (e) { /* gone */ } });
            capNodes = [];
            if (cap) { try { cap.close(); } catch (e) { /* closed */ } cap = null; }
            flush(true);
            try { play.close(); } catch (e) { /* closed */ }
        }

        function addUsage(u) {
            var part = function (list, modality) {
                var n = 0;
                (list || []).forEach(function (d) { if (d && d.modality === modality) { n += Number(d.tokenCount) || 0; } });
                return n;
            };
            var s = usageSum || { inputTokens: 0, outputTokens: 0, inputAudioTokens: 0, outputAudioTokens: 0, inputTextTokens: 0, outputTextTokens: 0, cachedTokens: 0, thoughtsTokens: 0, totalTokens: 0 };
            s.inputTokens += Number(u.promptTokenCount) || 0;
            s.outputTokens += Number(u.responseTokenCount) || 0;
            s.inputAudioTokens += part(u.promptTokensDetails, 'AUDIO');
            s.outputAudioTokens += part(u.responseTokensDetails, 'AUDIO');
            s.inputTextTokens += part(u.promptTokensDetails, 'TEXT');
            s.outputTextTokens += part(u.responseTokensDetails, 'TEXT');
            s.cachedTokens += Number(u.cachedContentTokenCount) || 0;
            s.thoughtsTokens += Number(u.thoughtsTokenCount) || 0;
            s.totalTokens += Number(u.totalTokenCount) || 0;
            usageSum = s;
        }

        function usageSummary() {
            if (!usageSum) { return null; }
            var out = {};
            Object.keys(usageSum).forEach(function (k) { out[k] = usageSum[k]; });
            out.reports = stats.usageReports;
            return out;
        }

        ws = new window.WebSocket(o.url);
        ws.binaryType = 'arraybuffer';
        ws.onopen = function () {
            // The token already fixes the whole setup; the protocol still begins with a setup message.
            sendJson({ setup: { model: 'models/' + o.model } });
        };
        ws.onmessage = function (ev) {
            var parse = function (text) { var m; try { m = JSON.parse(text); } catch (x) { return; } onMessage(m); };
            if (typeof ev.data === 'string') { parse(ev.data); } else if (ev.data instanceof ArrayBuffer) { parse(new TextDecoder().decode(ev.data)); }
        };
        ws.onclose = function (ev) {
            stats.closeCode = ev.code;
            stats.closeReason = String(ev.reason || '').slice(0, 160);
            if (closed) { return; }
            closed = true;
            shut();
            var reason = stats.closeReason ? ': ' + stats.closeReason : (ev.code ? ' (code ' + ev.code + ')' : '');
            o.onClose(opened ? 'lost' : 'failed', opened
                ? 'The call dropped' + reason + '. Press Call Again — the customer calls back.'
                : 'Google Gemini did not accept the call' + reason + '.');
        };

        return {
            send: function (e) {
                if (closed || !e) { return; }
                if (e.type === 'response.create') {
                    var text = e.response && e.response.instructions;
                    if (!text) { return; } // a bare "respond" has no Live API meaning
                    sendJson({ clientContent: { turns: [{ role: 'user', parts: [{ text: '[Phone system: ' + text + ']' }] }], turnComplete: true } });
                    return;
                }
                if (e.type === 'conversation.item.create' && e.item && e.item.type === 'function_call_output') {
                    var callId = e.item.call_id;
                    if (!callId || answeredCalls[callId]) { return; } // answered once
                    answeredCalls[callId] = true;
                    // The customer goes on after its typing pause: what it says next is a new reply.
                    if (callNames[callId] === 'wait_for_typing') { pausedResp = null; }
                    // end_call ends the call: a tool response would only make the model speak again as the line
                    // closes (seen on a live call — "Yes, that's…" restarted). The page hangs up; nothing is sent.
                    if (callNames[callId] === 'end_call') { return; }
                    var result;
                    try { result = JSON.parse(e.item.output); } catch (x) { result = { output: String(e.item.output || '') }; }
                    var response = { result: result };
                    // check_read_back (BLOCKING) is what the customer answers the employee with, and wait_for_typing
                    // (BLOCKING) tells it to go on with its address; any other tool's result never prompts another reply.
                    if (o.toolScheduling && callNames[callId] !== 'check_read_back' && callNames[callId] !== 'wait_for_typing') { response.scheduling = 'SILENT'; }
                    sendJson({ toolResponse: { functionResponses: [{ id: callId, name: callNames[callId] || 'end_call', response: response }] } });
                }
            },
            close: function () {
                if (closed) { return; }
                closed = true;
                shut();
                try { ws.close(1000, 'call ended'); } catch (e) { /* closed */ }
            },
            outputStream: tap.stream,
            // The customer's voice for a training recording: unaffected by volumeControl (at 0 it is still recorded).
            get recordStream() {
                if (!raw) {
                    raw = play.createMediaStreamDestination();
                    sources.forEach(function (s) { try { s.connect(raw); } catch (e) { /* already ended */ } });
                }
                return raw.stream;
            },
            volumeControl: {
                set volume(v) { gain.gain.value = Number(v); },
                get volume() { return gain.gain.value; },
            },
            stats: function () {
                return { usage: usageSummary(), usageScope: 'sum_of_turn_reports', goAway: stats.goAway, closeCode: stats.closeCode };
            },
        };
    }

    /*
     * options: { micLevel(): RMS, aiLevel(): RMS, timers: the window whose timers run (the visible one) }
     */
    function metrics(o) {
        var timers = o.timers || window;
        var startedAt = Date.now();
        var connectMs = null;
        var latencies = [];
        var lastVoice = 0;
        var lastAiEnd = 0;
        var aiOn = false;
        var aiQuietSince = 0;
        var counts = { interruptions: 0, toolCalls: 0, toolFailures: 0, emptyTranscripts: 0 };
        var agentLines = {};
        var customerLines = {};
        var turnIds = {};
        var usage = { inputTokens: 0, outputTokens: 0, inputAudioTokens: 0, outputAudioTokens: 0, inputTextTokens: 0, outputTextTokens: 0, cachedTokens: 0, totalTokens: 0, reports: 0 };
        var summed = false;
        var MIC_SPEECH = 0.02;
        var AI_AUDIBLE = 0.01;

        var timer = timers.setInterval(function () {
            var now = Date.now();
            if (o.micLevel() > MIC_SPEECH) { lastVoice = now; }
            if (o.aiLevel() > AI_AUDIBLE) {
                // The customer became audible: if the employee spoke since the customer last went quiet, the wait
                // from the employee's last sound to this one is one answer's response time.
                if (!aiOn) {
                    aiOn = true;
                    if (lastVoice > 0 && lastVoice > lastAiEnd) { latencies.push(now - lastVoice); }
                }
                aiQuietSince = 0;
            } else if (aiOn) {
                if (!aiQuietSince) { aiQuietSince = now; } else if (now - aiQuietSince > 400) { aiOn = false; lastAiEnd = aiQuietSince; }
            }
        }, 50);

        return {
            connected: function () { if (connectMs === null) { connectMs = Date.now() - startedAt; } },
            toolFailed: function () { counts.toolFailures += 1; },
            event: function (e) {
                if (!e || !e.type) { return; }
                if (e.type === 'output_audio_buffer.cleared') { counts.interruptions += 1; }
                if (e.type === 'conversation.item.input_audio_transcription.completed' && e.item_id && String(e.transcript || '').trim() !== '') { agentLines[e.item_id] = true; }
                if (e.type === 'conversation.item.input_audio_transcription.failed') { counts.emptyTranscripts += 1; }
                if (e.type === 'response.output_audio_transcript.done' && e.item_id && String(e.transcript || '').trim() !== '') { customerLines[e.item_id] = true; }
                if (e.type === 'response.done') {
                    var r = e.response || {};
                    (r.output || []).forEach(function (item) {
                        if (item.type === 'function_call') { counts.toolCalls += 1; }
                        if (item.type === 'message' && r.status === 'completed') { turnIds[item.id || ('r' + Object.keys(turnIds).length)] = true; }
                    });
                    var u = r.usage;
                    if (u && typeof u === 'object') {
                        // OpenAI reports usage on every response: summed for the call.
                        var inD = u.input_token_details || {};
                        var outD = u.output_token_details || {};
                        usage.inputTokens += Number(u.input_tokens) || 0;
                        usage.outputTokens += Number(u.output_tokens) || 0;
                        usage.inputAudioTokens += Number(inD.audio_tokens) || 0;
                        usage.inputTextTokens += Number(inD.text_tokens) || 0;
                        usage.cachedTokens += Number(inD.cached_tokens) || 0;
                        usage.outputAudioTokens += Number(outD.audio_tokens) || 0;
                        usage.outputTextTokens += Number(outD.text_tokens) || 0;
                        usage.totalTokens += Number(u.total_tokens) || 0;
                        usage.reports += 1;
                        summed = true;
                    }
                }
            },
            summary: function (provider) {
                timers.clearInterval(timer);
                var out = {
                    connectMs: connectMs,
                    latencyMs: latencies.slice(0, 300),
                    turns: Object.keys(turnIds).length,
                    interruptions: counts.interruptions,
                    toolCalls: counts.toolCalls,
                    toolFailures: counts.toolFailures,
                    emptyTranscripts: counts.emptyTranscripts,
                    agentLines: Object.keys(agentLines).length,
                    customerLines: Object.keys(customerLines).length,
                    usage: summed ? usage : null,
                    usageScope: summed ? 'sum_of_responses' : null,
                };
                if (provider && provider.usage) { out.usage = provider.usage; out.usageScope = provider.usageScope || null; }
                if (provider) { out.goAway = provider.goAway || 0; out.closeCode = provider.closeCode; }
                return out;
            },
        };
    }

    window.AotVoice = { gemini: gemini, metrics: metrics, rms: rms, recorder: recorder };
}());
