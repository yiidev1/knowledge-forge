/*
 * Training call recordings with Google Gemini Live as the AI customer, end to end in real Chrome — against a LOCAL
 * Gemini stand-in run by THIS script (no request reaches Google, nothing is paid). A TRAINEE signs in through the
 * real /login (Order58 sign-in stand-in), their AI Tool is Google Gemini, and every attempt is recorded here
 * (AI_TRAINING_RECORDING_INTERVAL=1). The AI customer speaks a 1250 Hz tone as Gemini does (24 kHz PCM over the Live
 * WebSocket, played by the page); the trainee's microphone is a 350 Hz tone.
 *
 * Checks: the Gemini call connects and the trainee is told it is recorded; parts are saved during the call; the
 * trainee turns their speaker volume to 0 and the AI customer is STILL in the recording (it is taken from the call,
 * before the trainee's volume — what the trainee hears is their own choice); End call closes it as available, a
 * seekable file of the whole call with both voices; the attempt keeps provider gemini and recording number 1; the
 * call itself was not disturbed (the microphone kept streaming to Gemini).
 *
 *   KF_FIXTURES, KF_MOCK_USERS, KF_DEMO_DIR, KF_REC_DIR as in ai-training-recording-panel.js, plus the app started with
 *   GEMINI_API_KEY=e2e-gemini-key GEMINI_API_BASE_URL=http://127.0.0.1:8097 GEMINI_WEBSOCKET_URL=ws://127.0.0.1:8097
 *   AI_TRAINING_RECORDING_ENABLED=1 AI_TRAINING_RECORDING_INTERVAL=1 AI_TRAINING_RECORDING_DIR=$KF_REC_DIR
 *   (cd tests/E2E && node ai-training-recording-gemini.js)
 */
'use strict';
const fs = require('fs');
const path = require('path');
const http = require('http');
const { execFileSync } = require('child_process');
const { WebSocketServer } = require('ws');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const REC_DIR = process.env.KF_REC_DIR;
const DB = process.env.KF_TEST_DB || 'knowledge_forge_test';
const KEY = 'e2e-gemini-key';
const WS_PATH = '/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';
const S = fx.store;
const O = fx.order;
const TRAINEE = '__kf_e2e_tr_trainee__';
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + String(detail).slice(0, 240) + ']')); if (!ok) failures++; };
const until = async (fn, ms) => { const end = Date.now() + (ms || 10000); let v; while (Date.now() < end) { v = await fn(); if (v) return v; await wait(200); } return v; };
const pipText = (p) => p.evaluate(() => { const w = window.documentPictureInPicture && window.documentPictureInPicture.window; return w ? w.document.body.innerText : ''; });
// The tone's level in the recording (dB RMS), from `from` seconds on (to look only at a stretch after a change).
const level = (file, hz, from) => {
    const out = execFileSync('sh', ['-c', 'ffmpeg -hide_banner -nostats -ss "$2" -i "$0" -af "bandpass=f=$1:width_type=h:w=80,astats=measure_overall=RMS_level:measure_perchannel=none" -f null - 2>&1', file, String(hz), String(from || 0)]).toString();
    const m = out.match(/RMS level dB:\s*(-?[\d.]+|-inf)/);
    return m ? (m[1] === '-inf' ? -200 : Number(m[1])) : null;
};
// The trainee's microphone: a steady 350 Hz tone (a real microphone is never silent; the AI customer is 1250 Hz).
const FAKE_MIC = () => {
    navigator.mediaDevices.getUserMedia = async () => {
        const ctx = new AudioContext();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.frequency.value = 350;
        gain.gain.value = 0.2;
        const dest = ctx.createMediaStreamDestination();
        osc.connect(gain); gain.connect(dest); osc.start();
        if (ctx.state !== 'running') { try { await ctx.resume(); } catch (e) { /* ignore */ } }
        return dest.stream;
    };
};

/* ---- the Gemini Live stand-in: a token, the locked WebSocket, and the customer speaking a 1250 Hz tone ---- */

const gemini = { tokens: 0, issued: {}, used: {}, sockets: 0, audioIn: 0, timers: [] };
const tone = (seconds) => {
    const n = Math.round(24000 * seconds);
    const b = Buffer.alloc(n * 2);
    for (let i = 0; i < n; i++) b.writeInt16LE(Math.round(Math.sin(i * 2 * Math.PI * 1250 / 24000) * 9000), i * 2);
    return b.toString('base64');
};
const usage = { promptTokenCount: 1500, responseTokenCount: 120, totalTokenCount: 1620, promptTokensDetails: [{ modality: 'AUDIO', tokenCount: 300 }, { modality: 'TEXT', tokenCount: 1200 }], responseTokensDetails: [{ modality: 'AUDIO', tokenCount: 120 }] };
const rest = http.createServer((req, res) => {
    let body = '';
    req.on('data', (d) => { body += d; });
    req.on('end', () => {
        if (req.method === 'POST' && req.url === '/v1beta/auth_tokens' && req.headers['x-goog-api-key'] === KEY) {
            gemini.tokens += 1;
            const name = 'auth_tokens/e2e-rec-' + gemini.tokens;
            gemini.issued[name] = true;
            res.writeHead(200, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ name }));
            return;
        }
        res.writeHead(404); res.end();
    });
});
const wss = new WebSocketServer({ noServer: true });
rest.on('upgrade', (req, socket, head) => {
    const url = new URL(req.url, 'http://127.0.0.1');
    const token = url.searchParams.get('access_token');
    if (url.pathname !== WS_PATH || !gemini.issued[token] || gemini.used[token]) { socket.destroy(); return; }
    gemini.used[token] = true;
    wss.handleUpgrade(req, socket, head, (ws) => {
        gemini.sockets += 1;
        let first = true;
        let chunk = 0;
        let timer = null;
        ws.on('message', (data) => {
            const m = JSON.parse(String(data));
            if (m.realtimeInput && m.realtimeInput.audio) { gemini.audioIn += 1; }
            if (!first) { return; }
            first = false;
            ws.send(JSON.stringify({ setupComplete: {} }));
            // The customer talks: one second of voice every second, a short turn every four.
            timer = setInterval(() => {
                if (ws.readyState !== 1) { return; }
                ws.send(JSON.stringify({ serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: tone(1) } }] } } }));
                chunk += 1;
                if (chunk % 4 === 0) {
                    ws.send(JSON.stringify({ serverContent: { outputTranscription: { text: 'Hi, I would like to place an order.' } } }));
                    ws.send(JSON.stringify({ serverContent: { turnComplete: true }, usageMetadata: usage }));
                }
            }, 1000);
            gemini.timers.push(timer);
        });
        ws.on('close', () => { if (timer) { clearInterval(timer); } });
    });
});

(async () => {
    await new Promise((r) => rest.listen(8097, '127.0.0.1', r));
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.googleapis.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
    const ctx = await browser.createBrowserContext();
    const p = await ctx.newPage();
    p.on('dialog', (d) => d.accept());
    const errors = [];
    p.on('pageerror', (e) => errors.push(e.message));
    await p.evaluateOnNewDocument(FAKE_MIC);
    await p.setViewport({ width: 1400, height: 900 });
    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', TRAINEE);
    await p.type('input[name="password"]', fx.mock.password);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    const traineeId = sql("SELECT admin_id FROM order58_agents WHERE username='" + TRAINEE + "'");
    sql("DELETE FROM ai_training_recording_counters WHERE person_key='person:" + traineeId + "'");
    // This trainee's AI Tool: Google Gemini (as the AI Tool Settings dialog saves it).
    sql("INSERT INTO ai_training_preferences (actor_type, actor_id, ai_provider, updated_at) VALUES ('TRAINEE', " + traineeId + ", 'gemini', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE ai_provider = 'gemini'");
    const recRows = (attempt) => sql("SELECT CONCAT_WS('|', r.call_no, r.status, r.bytes > 0, r.chunks, IFNULL(r.duration_seconds,'-'), r.file_name, r.ai_provider) FROM ai_training_call_recordings r JOIN ai_training_attempts a ON a.id = r.attempt_id WHERE a.public_id='" + attempt + "' ORDER BY r.call_no").split('\n').filter(Boolean);

    console.log('1. A Gemini training call, recorded from the line opening:');
    const listing = '/agent/ai-training?store=' + S;
    const btn = 'form[action$="/order/original/' + S + '/' + O + '/train"] button';
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await p.click(btn);
    await wait(1500);
    if (!(await p.evaluate(() => !!window.__aotPanel && window.__aotPanel.state() !== 'closed'))) { await p.click(btn); }
    for (const t of browser.targets()) { if (t.type() === 'page' && /order58\.com/.test(t.url())) { const tp = await t.page(); if (tp && tp !== p) await tp.close(); } }
    await p.bringToFront();
    const live = await until(() => p.evaluate(() => window.__aotPanel && window.__aotPanel.state() === 'live'), 15000);
    const attempt = await p.evaluate(() => window.__aotPanel.attempt());
    const opened = Date.now();
    check('the call connected over the Gemini WebSocket stand-in', !!live && gemini.sockets === 1, 'sockets ' + gemini.sockets);
    const notice = await until(async () => /recorded for training review/.test(await pipText(p)), 4000);
    check('the trainee is told the call is recorded', !!notice);

    console.log('2. The trainee turns their speaker volume to 0 — the recording still has the AI customer:');
    const muted = await p.evaluate(() => {
        const w = window.documentPictureInPicture.window;
        const slider = w && w.document.querySelector('.aot-pip__volume input');
        if (!slider) { return 'no slider'; }
        slider.value = '0';
        slider.dispatchEvent(new w.Event('input', { bubbles: true }));
        const speaker = [...w.document.querySelectorAll('button')].find((b) => b.getAttribute('aria-label') === 'Volume' || b.title === 'Volume');
        return slider.value + '|' + (speaker ? speaker.classList.contains('is-off') : 'no speaker button');
    });
    check('the volume slider is at 0 (the speaker shows off)', muted === '0|true', muted);
    await wait(12000);
    const during = recRows(attempt);
    check('parts were saved during the call (not only at the end)', during.length === 1 && /\|recording\|1\|/.test(during[0]), during.join(' / '));
    await p.evaluate(() => window.__aotPanel.endCall());
    const closed = await until(() => { const r = recRows(attempt); return r.length === 1 && !/\|recording\|/.test(r[0]) ? r : null; }, 15000);
    const seconds = Math.round((Date.now() - opened) / 1000);
    check('End call closes it as available, with its length, provider gemini', !!closed && /^1\|available\|1\|\d+\|\d+\|.+\|gemini$/.test(closed[0]), (closed || []).join(' / '));
    const file = closed ? path.join(REC_DIR, closed[0].split('|')[5]) : '';
    const dur = file ? Number(execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nk=1:nw=1', file]).toString().trim()) : 0;
    check('the file is a seekable recording of the whole call (from the line opening)', dur >= seconds - 4 && dur <= seconds + 2, dur + ' s of a ' + seconds + ' s call');
    // Measured from 4 s on — after the volume went to 0 — so the first moments at full volume cannot hide a silent rest.
    const mic = file ? level(file, 350, 4) : null;
    const ai = file ? level(file, 1250, 4) : null;
    check('BOTH sides are in it after the volume went to 0: the microphone (350 Hz) and the Gemini customer (1250 Hz)', mic !== null && ai !== null && mic > -45 && ai > -45, 'from 4 s: mic ' + mic + ' dB, ai ' + ai + ' dB');
    check('…the attempt is Gemini, number 1 of this person, selected', sql("SELECT CONCAT_WS('|', ai_provider, recording_seq, recording_selected) FROM ai_training_attempts WHERE public_id='" + attempt + "'") === 'gemini|1|1');
    check('the call itself was not disturbed: the microphone kept streaming to Gemini', gemini.audioIn > 20, gemini.audioIn + ' audio messages');
    check('no script errors on the trainee\'s page', errors.length === 0, errors.join(' | '));

    sql("DELETE FROM ai_training_preferences WHERE actor_type='TRAINEE' AND actor_id=" + traineeId);
    gemini.timers.forEach((t) => clearInterval(t));
    await browser.close();
    rest.close();
    console.log(failures === 0 ? 'ALL PASS' : failures + ' FAILURE(S)');
    process.exit(failures === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(2); });
