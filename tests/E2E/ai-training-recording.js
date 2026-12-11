/*
 * Training call recordings — the browser recorder (AotVoice.recorder in assets/ai-training/voice.js) in real Chrome,
 * against a local stand-in for the upload endpoints. No app server, no provider, nothing paid.
 *
 * Two synthetic voices are recorded at once: "the trainee's microphone" (a 350 Hz tone) and "the AI customer"
 * (1250 Hz). The stand-in receives the parts as the app's endpoint would (in order, once each), assembles the file and
 * ffmpeg checks it: a valid WebM/Opus file of the call's length, BOTH voices present (and nothing else loud), parts
 * sent while recording (not all at the end), a part that failed once retried (the file still complete and in order),
 * and an upload that keeps failing never breaking the page (the recording just ends early, marked incomplete).
 *
 *   (cd tests/E2E && node ai-training-recording.js)
 */
'use strict';
const fs = require('fs');
const os = require('os');
const path = require('path');
const http = require('http');
const { execFileSync } = require('child_process');
const puppeteer = require('puppeteer-core');

const VOICE = fs.readFileSync(path.join(__dirname, '..', '..', 'assets', 'ai-training', 'voice.js'), 'utf8');
const PORT = 8101;
const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'kf-rec-e2e-'));
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + String(detail).slice(0, 240) + ']')); if (!ok) failures++; };
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

// ---- the upload stand-in: parts in order, once each (as DbCallRecordingRepository), plus scripted failures ----
let state;
const reset = (opts) => { state = Object.assign({ parts: [], arrivals: [], finished: null, failOnce: {}, failAll: false }, opts || {}); };
const server = http.createServer((req, res) => {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
        const url = new URL(req.url, 'http://x');
        const json = (code, body) => { res.writeHead(code, { 'Content-Type': 'application/json' }); res.end(JSON.stringify(body)); };
        if (req.method === 'GET') { res.writeHead(200, { 'Content-Type': 'text/html' }); res.end('<!doctype html><title>rec</title>'); return; }
        if (url.pathname === '/rec') {
            const part = Number(url.searchParams.get('part'));
            state.arrivals.push({ part, at: Date.now(), header: req.headers['x-csrf-token'] });
            if (state.failAll) { json(413, { ok: false, next: state.parts.length, reason: 'too_large' }); return; }
            if (state.failOnce[part]) { delete state.failOnce[part]; json(503, { ok: false, next: state.parts.length, reason: 'storage' }); return; }
            if (part < state.parts.length) { json(200, { ok: true, next: state.parts.length, reason: 'duplicate' }); return; }
            if (part > state.parts.length) { json(409, { ok: false, next: state.parts.length, reason: 'gap' }); return; }
            state.parts.push(Buffer.concat(chunks));
            json(200, { ok: true, next: state.parts.length, reason: '' });
            return;
        }
        if (url.pathname === '/rec/finish') {
            const body = Buffer.concat(chunks).toString('latin1');
            state.finished = { complete: /name="complete"\r\n\r\n1/.test(body), seconds: (body.match(/name="seconds"\r\n\r\n(\d+)/) || [])[1] };
            json(200, { status: 'available' });
            return;
        }
        json(404, {});
    });
});

const level = (file, hz) => {
    const out = execFileSync('sh', ['-c', 'ffmpeg -hide_banner -nostats -i "$0" -af "bandpass=f=$1:width_type=h:w=80,astats=measure_overall=RMS_level:measure_perchannel=none" -f null - 2>&1', file, String(hz)]).toString();
    const m = out.match(/RMS level dB:\s*(-?[\d.]+|-inf)/);
    return m ? (m[1] === '-inf' ? -200 : Number(m[1])) : null;
};
// The server's own close of a recorded call (CallRecordingStore::finalise): checked, remuxed (no re-encoding) so it
// carries its length and seek index, and measured. Run on the parts exactly as they arrived.
const finalise = (raw) => {
    const name = '2026-12/' + 'ab'.repeat(16) + '-1.webm';
    fs.mkdirSync(path.join(tmp, '2026-12'), { recursive: true });
    fs.copyFileSync(raw, path.join(tmp, name));
    const php = "require '" + path.join(__dirname, '..', '..', 'vendor', 'autoload.php') + "'; echo var_export((new App\\Training\\Infrastructure\\CallRecordingStore($argv[1]))->finalise($argv[2]), true);";
    const seconds = execFileSync('php', ['-r', php, tmp, name]).toString().trim();
    return { seconds, file: path.join(tmp, name) };
};
const analyse = (file) => {
    const duration = Number(execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nk=1:nw=1', file]).toString().trim()) || null;
    const codec = execFileSync('ffprobe', ['-v', 'error', '-select_streams', 'a:0', '-show_entries', 'stream=codec_name', '-of', 'default=nk=1:nw=1', file]).toString().trim();
    return { duration, codec, mic: level(file, 350), ai: level(file, 1250), other: level(file, 3000) };
};

// In the page: two tones as two MediaStreams (the call's microphone and the AI customer's audio), recorded together.
const RECORD = async (seconds, stopComplete) => {
    const tone = (hz) => {
        const ctx = new AudioContext();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.frequency.value = hz;
        gain.gain.value = 0.3;
        const dest = ctx.createMediaStreamDestination();
        osc.connect(gain); gain.connect(dest); osc.start();
        return dest.stream;
    };
    const rec = window.AotVoice.recorder({ mic: tone(350), ai: tone(1250), url: '/rec', finishUrl: '/rec/finish', call: 1, token: 'csrf-123' });
    if (!rec) { return 'no recorder'; }
    await new Promise((r) => setTimeout(r, seconds * 1000));
    rec.stop(stopComplete, seconds);
    return 'ok';
};

(async () => {
    await new Promise((r) => server.listen(PORT, '127.0.0.1', r));
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--autoplay-policy=no-user-gesture-required'] });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto('http://127.0.0.1:' + PORT + '/', { waitUntil: 'load' });
    await page.addScriptTag({ content: VOICE });

    console.log('1. Both voices, recorded together, sent in parts while recording:');
    reset({ failOnce: { 1: true } });
    const started = Date.now();
    check('this browser can record (MediaRecorder, Opus/WebM)', (await page.evaluate(RECORD, 12, true)) === 'ok');
    for (let i = 0; i < 50 && !state.finished; i++) { await wait(200); }
    const firstArrival = state.arrivals.length ? state.arrivals[0].at - started : null;
    check('parts arrive while the call goes on (the first within ~6 s), not all at the end', firstArrival !== null && firstArrival < 7000 && state.parts.length >= 3, 'first after ' + firstArrival + ' ms, ' + state.parts.length + ' parts');
    check('every part carries the CSRF token header', state.arrivals.every((a) => a.header === 'csrf-123'));
    check('a part that failed once (503) was sent again — and applied once, in order', state.arrivals.filter((a) => a.part === 1).length === 2 && state.parts.length === new Set(state.arrivals.filter((a) => a.part < state.parts.length).map((a) => a.part)).size);
    check('the recording is closed as complete with its length', !!state.finished && state.finished.complete === true && Number(state.finished.seconds) === 12, JSON.stringify(state.finished));
    const file = path.join(tmp, 'both.webm');
    fs.writeFileSync(file, Buffer.concat(state.parts));
    check('the parts form one valid WebM file (starts with the EBML header)', fs.readFileSync(file).subarray(0, 4).toString('hex') === '1a45dfa3');
    const raw = analyse(file);
    check('as the browser sent it, the file has no length yet (MediaRecorder writes none)', raw.duration === null, JSON.stringify(raw));
    const closed = finalise(file);
    const a = analyse(closed.file);
    check('the server\'s close makes it a seekable Opus file of the call\'s length (remuxed, measured)', a.codec === 'opus' && a.duration > 9 && a.duration < 14 && Number(closed.seconds) >= 10 && Number(closed.seconds) <= 13, JSON.stringify({ closed: closed.seconds, duration: a.duration }));
    check('BOTH voices are in the recording (the microphone 350 Hz and the AI customer 1250 Hz), nothing else loud', a.mic !== null && a.ai !== null && a.mic > -40 && a.ai > -40 && a.other < Math.min(a.mic, a.ai) - 15, JSON.stringify(a));

    console.log('2. An upload that keeps failing never breaks the page; the recording ends early, marked incomplete:');
    reset({ failAll: true });
    check('the recorder runs and stops without an error', (await page.evaluate(RECORD, 6, true)) === 'ok');
    for (let i = 0; i < 40 && !state.finished; i++) { await wait(200); }
    check('…nothing more is sent after the server refuses, and the close says incomplete', state.arrivals.length === 1 && !!state.finished && state.finished.complete === false, state.arrivals.length + ' tries; ' + JSON.stringify(state.finished));

    console.log('3. A dropped call (stopped as not complete) is closed as partial:');
    reset();
    await page.evaluate(RECORD, 3, false);
    for (let i = 0; i < 30 && !state.finished; i++) { await wait(200); }
    check('closed with complete = 0 and what arrived kept', !!state.finished && state.finished.complete === false && state.parts.length >= 1, state.parts.length + ' parts');

    check('no script errors', errors.length === 0, errors.join(' | '));
    await browser.close();
    server.close();
    fs.rmSync(tmp, { recursive: true, force: true });
    console.log(failures === 0 ? 'ALL PASS' : failures + ' FAILURE(S)');
    process.exit(failures === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(2); });
