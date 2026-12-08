/*
 * AI Order Training — REAL voice latency measurement (PAID: one OpenAI Realtime call per run).
 * Run only with the owner's approval. Synthetic order only (seed-ai-training-voice.php), test database.
 *
 * The "employee" is a synthesized WAV fed to Chrome as the microphone; the page is the real one. The
 * script measures, per employee utterance, the time from the end of the employee's audio (microphone level
 * drops) to the first audible customer audio (remote level rises), plus what the Realtime event stream
 * says about each stage (VAD end-of-turn, response start, first audio out, tool round trips).
 *
 *   KF_FIXTURES=fixture.json KF_AGENT_WAV=agent.wav KF_MODE=session|panel node voice-latency.js
 */
const fs = require('fs');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const MODE = process.env.KF_MODE || 'session';
const ORDER = +(process.env.KF_ORDER || fx.order);
const MAX_SECONDS = +(process.env.KF_MAX_SECONDS || 150);
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

// Instrumentation, installed before any page script: taps the microphone, the customer's audio and the
// Realtime data channel. Levels are sampled every 20 ms in an AudioWorklet-free way (an AnalyserNode).
const INSTRUMENT = () => {
    window.__voice = { events: [], mic: [], ai: [], t0: performance.now() };
    const now = () => performance.now();
    const tap = (stream, into) => {
        try {
            const ctx = new AudioContext();
            const src = ctx.createMediaStreamSource(stream);
            const an = ctx.createAnalyser();
            an.fftSize = 512;
            src.connect(an);
            const buf = new Float32Array(an.fftSize);
            setInterval(() => {
                an.getFloatTimeDomainData(buf);
                let s = 0;
                for (let i = 0; i < buf.length; i++) s += buf[i] * buf[i];
                into.push([now(), Math.sqrt(s / buf.length)]);
            }, 20);
        } catch (e) { /* ignore */ }
    };
    const gum = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
    navigator.mediaDevices.getUserMedia = (c) => gum(c).then((s) => { tap(s, window.__voice.mic); return s; });
    const Orig = window.RTCPeerConnection;
    window.RTCPeerConnection = function (...a) {
        const pc = new Orig(...a);
        pc.addEventListener('track', (ev) => {
            // On the session page the customer plays in this document; in the floating panel it plays in
            // the panel's window, whose own meter is read instead.
            if (window.__aotPanel && window.__aotPanel.aiLevel) {
                setInterval(() => { window.__voice.ai.push([now(), window.__aotPanel.aiLevel()]); }, 20);
            } else if (ev.streams[0]) { tap(ev.streams[0], window.__voice.ai); }
        });
        const cdc = pc.createDataChannel.bind(pc);
        pc.createDataChannel = (...b) => {
            const dc = cdc(...b);
            dc.addEventListener('message', (m) => {
                try {
                    const e = JSON.parse(m.data);
                    const rec = { t: now(), type: e.type };
                    if (e.type === 'response.done') {
                        rec.usage = e.response && e.response.usage;
                        rec.tools = ((e.response && e.response.output) || []).filter((o) => o.type === 'function_call').map((o) => o.name);
                    }
                    if (e.type === 'response.output_audio_transcript.done') rec.text = e.transcript;
                    if (e.type === 'conversation.item.input_audio_transcription.completed') rec.text = e.transcript;
                    window.__voice.events.push(rec);
                } catch (err) { /* not json */ }
            });
            const send = dc.send.bind(dc);
            dc.send = (d) => { try { const e = JSON.parse(d); window.__voice.events.push({ t: now(), type: 'SENT:' + e.type }); } catch (err) { /* */ } return send(d); };
            return dc;
        };
        return pc;
    };
    window.RTCPeerConnection.prototype = Orig.prototype;
};

function segments(samples, threshold, holdMs) {
    const out = [];
    let start = null; let last = null;
    for (const [t, v] of samples) {
        if (v > threshold) { if (start === null) start = t; last = t; } else if (start !== null && t - last > holdMs) { out.push([start, last]); start = null; }
    }
    if (start !== null) out.push([start, last]);
    return out;
}
const pct = (arr, p) => { if (!arr.length) return null; const s = [...arr].sort((a, b) => a - b); return Math.round(s[Math.min(s.length - 1, Math.floor(p * (s.length - 1) + 0.5))]); };

(async () => {
    const browser = await puppeteer.launch({
        executablePath: '/usr/bin/google-chrome', headless: false,
        args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--use-file-for-fake-audio-capture=' + process.env.KF_AGENT_WAV + '%noloop', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND'],
    });
    const ctx = browser.defaultBrowserContext();
    const p = await ctx.newPage();
    await p.setViewport({ width: 1400, height: 900 });
    await p.evaluateOnNewDocument(INSTRUMENT);
    p.on('dialog', (d) => d.accept());
    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', fx.admin);
    await p.type('input[name="password"]', fx.adminPassword);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    await p.goto(BASE + '/ai-training?store=' + fx.store, { waitUntil: 'networkidle0' });
    let host = p;
    if (MODE === 'session') {
        await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form[action$="/' + ORDER + '/train"] button')]);
        await p.click('[data-call-start]');
    } else {
        const btn = 'form[action$="/' + ORDER + '/train"] button';
        await p.click(btn);
        await wait(2000);
        // The first press may only settle the microphone permission; the second opens the panel.
        if (!(await p.evaluate(() => !!window.__aotPanel))) { await p.click(btn); await wait(3000); }
        for (const t of browser.targets()) { if (t.type() === 'page' && /order58\.com/.test(t.url())) { const tp = await t.page(); if (tp && tp !== p) await tp.close(); } }
        await p.bringToFront();
        await wait(1000);
        await p.evaluate(() => window.__aotPanel && window.__aotPanel.startCall());
    }
    const started = Date.now();
    let ended = false;
    let submitted = false;
    while (Date.now() - started < MAX_SECONDS * 1000) {
        await wait(1000);
        if (process.env.KF_SUBMIT_AT && !submitted && Date.now() - started > +process.env.KF_SUBMIT_AT * 1000) {
            // The listener's part: the trainee's Practice Order arrives as a demo-order file mid-call.
            submitted = true;
            const demoId = fx.demoId;
            const demo = Object.assign({}, fx.demoTemplate, { id: demoId, is_test: 1, created_at: Math.floor(Date.now() / 1000), updated_at: Math.floor(Date.now() / 1000) });
            demo.items = (fx.demoTemplate.items || []).map((i) => Object.assign({}, i, { order_id: demoId }));
            fs.mkdirSync(process.env.KF_DEMO_DIR, { recursive: true });
            fs.writeFileSync(process.env.KF_DEMO_DIR + '/' + ORDER + '-' + demoId + '.json', JSON.stringify(demo));
            console.error('demo order written at ' + Math.round((Date.now() - started) / 1000) + ' s');
        }
        ended = await host.evaluate(() => (window.__aotPanel ? window.__aotPanel.state() === 'ended' : ((document.querySelector('[data-call-state]') || {}).textContent || '').includes('ended')));
        if (ended) break;
    }
    if (!ended) {
        await host.evaluate(() => { if (window.__aotPanel) window.__aotPanel.endCall(); else { const b = document.querySelector('[data-call-end]'); if (b && !b.disabled) b.click(); } });
    }
    await wait(2500);
    const panelState = await host.evaluate(() => (window.__aotPanel ? { phase: window.__aotPanel.state(), training: window.__aotPanel.training() } : null));
    const v = await host.evaluate(() => window.__voice);
    await browser.close();

    const mic = segments(v.mic, 0.02, 450);
    const ai = segments(v.ai, 0.01, 450);
    const ev = v.events;
    const turns = [];
    for (let i = 0; i < mic.length; i++) {
        const end = mic[i][1];
        const nextMic = mic[i + 1] ? mic[i + 1][0] : Infinity;
        const onset = ai.find((s) => s[0] > end && s[0] < nextMic && s[0] - end < 10000);
        const stopped = ev.find((e) => e.type === 'input_audio_buffer.speech_stopped' && e.t > end - 200 && e.t < end + 8000);
        const created = ev.find((e) => e.type === 'response.created' && e.t > end && e.t < end + 10000);
        const out = ev.find((e) => e.type === 'output_audio_buffer.started' && e.t > end && e.t < end + 10000);
        turns.push({
            employeeEndToAudible: onset ? Math.round(onset[0] - end) : null,
            vadEndOfTurn: stopped ? Math.round(stopped.t - end) : null,
            responseCreated: created ? Math.round(created.t - end) : null,
            firstAudioOut: out ? Math.round(out.t - end) : null,
        });
    }
    // Tool round trips: a response that ended with a function call → the next response it caused.
    const toolTrips = [];
    ev.forEach((e, i) => {
        if (e.type === 'response.done' && e.tools && e.tools.length) {
            const nxt = ev.slice(i + 1).find((x) => x.type === 'output_audio_buffer.started');
            if (nxt) toolTrips.push(Math.round(nxt.t - e.t));
        }
    });
    // Gaps inside the customer's speech: silences of 300–2000 ms between audible segments of one reply.
    const fine = segments(v.ai, 0.01, 120);
    const gaps = [];
    for (let i = 1; i < fine.length; i++) { const g = fine[i][0] - fine[i - 1][1]; if (g > 300 && g < 2000) gaps.push(Math.round(g)); }
    const usage = ev.filter((e) => e.usage).reduce((a, e) => { const u = e.usage; a.input += u.input_tokens || 0; a.output += u.output_tokens || 0; a.inAudio += (u.input_token_details || {}).audio_tokens || 0; a.outAudio += (u.output_token_details || {}).audio_tokens || 0; a.cachedIn += (u.input_token_details || {}).cached_tokens || 0; return a; }, { input: 0, output: 0, inAudio: 0, outAudio: 0, cachedIn: 0 });
    const lat = turns.map((t) => t.employeeEndToAudible).filter((x) => x !== null);
    const report = {
        mode: MODE, order: ORDER, panel: panelState, callSeconds: Math.round((Date.now() - started) / 1000), endedByItself: ended,
        employeeUtterances: mic.length, answered: lat.length,
        latencyMs: { p50: pct(lat, 0.5), p95: pct(lat, 0.95), min: lat.length ? Math.min(...lat) : null, max: lat.length ? Math.max(...lat) : null },
        vadEndOfTurnMs: { p50: pct(turns.map((t) => t.vadEndOfTurn).filter((x) => x !== null), 0.5) },
        firstAudioOutMs: { p50: pct(turns.map((t) => t.firstAudioOut).filter((x) => x !== null), 0.5) },
        toolRoundTripsMs: toolTrips, toolCalls: ev.filter((e) => e.tools).flatMap((e) => e.tools),
        speechGapsMs: { count: gaps.length, p50: pct(gaps, 0.5), max: gaps.length ? Math.max(...gaps) : null },
        usage, turns,
        transcript: ev.filter((e) => e.text).map((e) => (e.type.startsWith('response') ? 'CUSTOMER: ' : 'EMPLOYEE: ') + e.text),
    };
    console.log(JSON.stringify(report, null, 1));
})().catch((e) => { console.error(e); process.exit(2); });
