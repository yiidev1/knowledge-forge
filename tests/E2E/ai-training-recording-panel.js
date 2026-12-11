/*
 * Training call recordings end to end, in real Chrome: a TRAINEE signs in through the real /login (Order58 sign-in
 * stand-in), starts AI Order Training on the agent panel, and the server decides per person (every 2nd attempt
 * here: AI_TRAINING_RECORDING_INTERVAL=2) whether the call is recorded. The voice provider is a LOCAL stand-in (as in
 * ai-training-panel.js): the AI customer is a 1250 Hz tone over real WebRTC, the trainee's microphone a 350 Hz tone.
 * Nothing reaches OpenAI or Order58; test database only.
 *
 * Checks: attempt 1 not recorded (no notice, no upload); attempt 2 recorded from the moment the line opens — the
 * notice shown, parts sent during the call, both voices in the saved file, closed as available on End call; Call Again
 * recorded as its own call, the AI customer still in it with the trainee's speaker volume at 0; the decision and number
 * kept on the attempt; the administrator's report shows Listen, the
 * result page has a player per call and the audio streams (200, range 206); the trainee can never fetch it.
 *
 *   KF_FIXTURES, KF_MOCK_USERS, KF_DEMO_DIR, KF_REC_DIR as in ai-training-trainee.js, plus the app started with
 *   OPENAI_API_KEY=sk-local-test AI_TRAINING_REALTIME_BASE_URL=http://127.0.0.1:8098/v1 AI_TRAINING_RECORDING_ENABLED=1
 *   AI_TRAINING_RECORDING_INTERVAL=2 AI_TRAINING_RECORDING_DIR=$KF_REC_DIR  (cd tests/E2E && node ai-training-recording-panel.js)
 */
'use strict';
const fs = require('fs');
const path = require('path');
const http = require('http');
const { execFileSync } = require('child_process');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const REC_DIR = process.env.KF_REC_DIR;
const DB = process.env.KF_TEST_DB || 'knowledge_forge_test';
const S = fx.store;
const O = fx.order;
const TRAINEE = '__kf_e2e_tr_trainee__';
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + String(detail).slice(0, 240) + ']')); if (!ok) failures++; };
const until = async (fn, ms) => { const end = Date.now() + (ms || 10000); let v; while (Date.now() < end) { v = await fn(); if (v) return v; await wait(200); } return v; };
const pipClick = (p, text) => p.evaluate((t) => { const w = window.documentPictureInPicture.window; const b = w && [...w.document.querySelectorAll('button')].find((x) => x.textContent.includes(t)); if (b) { b.click(); return true; } return false; }, text);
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

(async () => {
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
    // The fake voice peer (the AI customer): answers the panel's offer with a 1250 Hz tone and a data channel.
    const peer = await browser.newPage();
    await peer.evaluate(() => {
        window.makeAnswer = async (offerSdp) => {
            const pc = new RTCPeerConnection();
            const ctx = new AudioContext();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            osc.frequency.value = 1250;
            gain.gain.value = 0.3;
            const dest = ctx.createMediaStreamDestination();
            osc.connect(gain); gain.connect(dest); osc.start();
            window.fake = { pc, gain };
            dest.stream.getAudioTracks().forEach((t) => pc.addTrack(t, dest.stream));
            pc.ondatachannel = (e) => { window.fake.dc = e.channel; };
            await pc.setRemoteDescription({ type: 'offer', sdp: offerSdp });
            await pc.setLocalDescription(await pc.createAnswer());
            await new Promise((r) => { if (pc.iceGatheringState === 'complete') { r(); return; } pc.addEventListener('icegatheringstatechange', () => { if (pc.iceGatheringState === 'complete') r(); }); setTimeout(r, 3000); });
            return pc.localDescription.sdp;
        };
    });
    let connects = 0;
    const provider = http.createServer((req, res) => {
        let body = '';
        req.on('data', (d) => { body += d; });
        req.on('end', async () => {
            if (req.url.endsWith('/realtime/client_secrets')) { res.writeHead(200, { 'Content-Type': 'application/json' }); res.end(JSON.stringify({ value: 'ek_local_test' })); return; }
            if (req.url.endsWith('/realtime/calls')) {
                connects++;
                const sdp = await peer.evaluate((o) => window.makeAnswer(o), body).catch(() => '');
                res.writeHead(201, { 'Content-Type': 'application/sdp' });
                res.end(sdp);
                return;
            }
            res.writeHead(404); res.end();
        });
    });
    await new Promise((r) => provider.listen(8098, '127.0.0.1', r));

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
    const listing = '/agent/ai-training?store=' + S;
    const btn = 'form[action$="/order/original/' + S + '/' + O + '/train"] button';
    const start = async () => {
        await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
        await p.click(btn);
        await wait(1500);
        if (!(await p.evaluate(() => !!window.__aotPanel && window.__aotPanel.state() !== 'closed'))) { await p.click(btn); }
        for (const t of browser.targets()) { if (t.type() === 'page' && /order58\.com/.test(t.url())) { const tp = await t.page(); if (tp && tp !== p) await tp.close(); } }
        await p.bringToFront();
        return until(() => p.evaluate(() => window.__aotPanel && window.__aotPanel.state() === 'live'), 15000);
    };
    const recRows = (attempt) => sql("SELECT CONCAT_WS('|', r.call_no, r.status, r.bytes > 0, r.chunks, IFNULL(r.duration_seconds,'-'), r.file_name) FROM ai_training_call_recordings r JOIN ai_training_attempts a ON a.id = r.attempt_id WHERE a.public_id='" + attempt + "' ORDER BY r.call_no").split('\n').filter(Boolean);

    console.log('1. The trainee\'s 1st attempt (interval 2): not recorded:');
    const live1 = await start();
    const a1 = await p.evaluate(() => window.__aotPanel.attempt());
    await wait(6000);
    const notice1 = await pipText(p);
    check('the call connected; no "recorded" notice; nothing uploaded', !!live1 && !/recorded for training review/.test(notice1) && recRows(a1).length === 0, notice1.replace(/\s+/g, ' ').slice(0, 120));
    check('…the attempt is number 1 of this person, not selected', sql("SELECT CONCAT_WS('|', recording_seq, recording_selected) FROM ai_training_attempts WHERE public_id='" + a1 + "'") === '1|0');
    await pipClick(p, 'Cancel Training');
    await wait(300);
    await pipClick(p, 'Press again to cancel');
    await wait(1500);
    await p.evaluate(() => window.documentPictureInPicture.window && window.documentPictureInPicture.window.close()).catch(() => null);

    console.log('2. The 2nd attempt: recorded — both voices, from the line opening, in parts, closed on End call:');
    const live2 = await start();
    const a2 = await p.evaluate(() => window.__aotPanel.attempt());
    const opened = Date.now();
    const notice2 = await until(async () => /recorded for training review/.test(await pipText(p)), 4000);
    check('the call connected and the trainee is told it is recorded', !!live2 && !!notice2);
    await peer.evaluate(() => { window.fake.gain.gain.value = 0.3; });
    await wait(12000);
    const during = recRows(a2);
    check('parts were saved during the call (not only at the end)', during.length === 1 && /\|recording\|1\|/.test(during[0]), during.join(' / '));
    await p.evaluate(() => window.__aotPanel.endCall());
    const closed = await until(() => { const r = recRows(a2); return r.length === 1 && !/\|recording\|/.test(r[0]) ? r : null; }, 15000);
    const seconds = Math.round((Date.now() - opened) / 1000);
    check('End call closes it as available, with its length', !!closed && /^1\|available\|1\|\d+\|\d+\|/.test(closed[0]), (closed || []).join(' / '));
    const file = closed ? path.join(REC_DIR, closed[0].split('|')[5]) : '';
    const dur = file ? Number(execFileSync('ffprobe', ['-v', 'error', '-show_entries', 'format=duration', '-of', 'default=nk=1:nw=1', file]).toString().trim()) : 0;
    check('the file is a seekable recording of the whole call (from the line opening)', dur >= seconds - 4 && dur <= seconds + 2, dur + ' s of a ' + seconds + ' s call');
    const mic = file ? level(file, 350) : null;
    const ai = file ? level(file, 1250) : null;
    check('BOTH sides are in it: the trainee\'s microphone (350 Hz) and the AI customer over WebRTC (1250 Hz)', mic !== null && ai !== null && mic > -45 && ai > -45, 'mic ' + mic + ' dB, ai ' + ai + ' dB');
    check('…the attempt is number 2 of this person, selected', sql("SELECT CONCAT_WS('|', recording_seq, recording_selected) FROM ai_training_attempts WHERE public_id='" + a2 + "'") === '2|1');

    console.log('3. Call Again: the same attempt, its own recorded call, no new number:');
    await pipClick(p, 'Call Again');
    await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'), 15000);
    // The trainee turns their speaker volume to 0 on this call: what they hear is their choice, the recording is not.
    const muted = await p.evaluate(() => {
        const w = window.documentPictureInPicture.window;
        const slider = w && w.document.querySelector('.aot-pip__volume input');
        if (!slider) { return 'no slider'; }
        slider.value = '0';
        slider.dispatchEvent(new w.Event('input', { bubbles: true }));
        return slider.value;
    });
    await wait(7000);
    await p.evaluate(() => window.__aotPanel.endCall());
    const both = await until(() => { const r = recRows(a2); return r.length === 2 && !/\|recording\|/.test(r[1]) ? r : null; }, 15000);
    check('two recorded calls, in order, both available', !!both && /^1\|available/.test(both[0]) && /^2\|available/.test(both[1]), (both || recRows(a2)).join(' / '));
    const file2 = both ? path.join(REC_DIR, both[1].split('|')[5]) : '';
    const ai2 = file2 ? level(file2, 1250, 3) : null;
    check('…the trainee\'s volume at 0 does not silence the AI customer in the recording', muted === '0' && ai2 !== null && ai2 > -45, 'slider ' + muted + ', from 3 s: ai ' + ai2 + ' dB');
    check('…still number 2 (Call Again takes no number)', sql("SELECT last_seq FROM ai_training_recording_counters WHERE person_key='person:" + traineeId + "'") === '2');

    console.log('4. The administrator listens; the trainee never can:');
    const adminUrl = '/admin/ai-training-reports/recording/';
    const src = sql("SELECT r.public_id FROM ai_training_call_recordings r JOIN ai_training_attempts a ON a.id = r.attempt_id WHERE a.public_id='" + a2 + "' AND r.call_no = 1");
    const denied = await p.evaluate(async (u) => { const r = await fetch(u, { redirect: 'follow' }); return { status: r.status, type: r.headers.get('content-type') || '', url: r.url }; }, adminUrl + src);
    check('the trainee cannot fetch the recording (sent to sign in, never audio)', !/audio\//.test(denied.type), JSON.stringify(denied));
    const actx = await browser.createBrowserContext();
    const ap = await actx.newPage();
    await ap.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await ap.type('input[name="username"]', fx.admin);
    await ap.type('input[name="password"]', fx.adminPassword);
    await Promise.all([ap.waitForNavigation({ waitUntil: 'networkidle0' }), ap.click('form button[type="submit"]')]);
    await ap.goto(BASE + '/admin/ai-training-reports/attempts?recording=available', { waitUntil: 'networkidle0' });
    const listed = await ap.evaluate((id) => { const td = document.querySelector('[data-trp-attempt="' + id + '"] [data-trp-recording]'); return td ? td.getAttribute('data-trp-recording') + '|' + td.textContent.trim() : ''; }, a2);
    check('AI Training Reports → Training Attempts: the recorded attempt shows Listen (filter "Recording available")', /^available\|▶ Listen/.test(listed), listed);
    await ap.goto(BASE + '/ai-training/attempt/' + a2 + '/result', { waitUntil: 'networkidle0' });
    const players = await ap.evaluate(() => [...document.querySelectorAll('#aot-recording audio')].map((a) => a.getAttribute('src')));
    check('the result page has a player for each call, in order (Call 1, Call 2)', players.length === 2 && (await ap.evaluate(() => document.querySelector('#aot-recording').innerText)).indexOf('Call 1') < (await ap.evaluate(() => document.querySelector('#aot-recording').innerText)).indexOf('Call 2'), JSON.stringify(players));
    const fetched = await ap.evaluate(async (u) => {
        const full = await fetch(u);
        const part = await fetch(u, { headers: { Range: 'bytes=0-99' } });
        return { full: full.status, type: full.headers.get('content-type'), bytes: (await full.arrayBuffer()).byteLength, part: part.status, range: part.headers.get('content-range') };
    }, players[0]);
    check('the administrator streams it (200 audio/webm) and can seek (range 206)', fetched.full === 200 && fetched.type === 'audio/webm' && fetched.bytes > 1000 && fetched.part === 206 && /^bytes 0-99\//.test(fetched.range || ''), JSON.stringify(fetched));
    const playable = await ap.evaluate(() => new Promise((res) => { const a = document.querySelector('#aot-recording audio'); if (a.readyState >= 1) { res(a.duration); return; } a.addEventListener('loadedmetadata', () => res(a.duration)); setTimeout(() => res(null), 5000); }));
    check('the browser\'s player reads its length (seekable)', typeof playable === 'number' && isFinite(playable) && playable > 5, String(playable));

    console.log('5. The order\'s results list: a play button that opens the recordings in a popup (administrators only):');
    await ap.goto(BASE + '/ai-training/order/original/' + S + '/' + O + '/results', { waitUntil: 'networkidle0' });
    const list = await ap.evaluate((a1, a2) => ({
        column: [...document.querySelectorAll('table thead th')].some((th) => th.textContent.trim() === 'Recording'),
        notRecorded: (document.querySelector('[data-aot-rec-open="aot-rec-' + a1 + '"]') === null),
        button: !!document.querySelector('[data-aot-rec-open="aot-rec-' + a2 + '"]'),
        loadedBeforeOpening: [...document.querySelectorAll('dialog[data-aot-rec-dialog] audio')].some((a) => a.readyState > 0),
    }), a1, a2);
    check('a Recording column; ▶ only on the recorded attempt (a dash on attempt 1); nothing loads before it is opened', list.column && list.notRecorded && list.button && !list.loadedBeforeOpening, JSON.stringify(list));
    await ap.click('[data-aot-rec-open="aot-rec-' + a2 + '"]');
    await wait(1500);
    const popup = await ap.evaluate(async (a2id) => {
        const d = document.getElementById('aot-rec-' + a2id);
        const audios = [...d.querySelectorAll('audio')];
        const first = audios[0];
        first.muted = true;
        await first.play();
        const t0 = first.currentTime;
        await new Promise((r) => setTimeout(r, 1500));
        return { open: d.open, url: location.pathname, calls: [...d.querySelectorAll('.aot-recording__call')].map((c) => c.querySelector('.aot-recording__label').textContent.split(' · ')[0]), lengths: audios.map((a) => Math.round(a.duration)), played: +(first.currentTime - t0).toFixed(2) };
    }, a2);
    check('the popup opens on the same page with BOTH calls, each with its player, and plays', popup.open && /\/results$/.test(popup.url) && popup.calls.join(',') === 'Call 1,Call 2' && popup.lengths.every((n) => n > 0) && popup.played > 0.8, JSON.stringify(popup));
    await ap.evaluate((a2id) => document.querySelector('#aot-rec-' + a2id + ' [data-aot-rec-close]').click(), a2);
    await wait(300);
    const shut = await ap.evaluate((a2id) => { const d = document.getElementById('aot-rec-' + a2id); return { open: d.open, paused: [...d.querySelectorAll('audio')].every((a) => a.paused) }; }, a2);
    check('closing the popup stops playback', !shut.open && shut.paused, JSON.stringify(shut));
    await p.goto(BASE + '/agent/ai-training/order/original/' + S + '/' + O + '/results', { waitUntil: 'networkidle0' });
    const own = await p.evaluate(() => ({ column: [...document.querySelectorAll('table thead th')].some((th) => th.textContent.trim() === 'Recording'), buttons: document.querySelectorAll('[data-aot-rec-open]').length, dialogs: document.querySelectorAll('dialog[data-aot-rec-dialog]').length, rows: document.querySelectorAll('table tbody tr').length }));
    check('the trainee\'s own results list has no Recording column, button or popup', own.rows >= 2 && !own.column && own.buttons === 0 && own.dialogs === 0, JSON.stringify(own));

    check('no script errors on the trainee\'s page', errors.length === 0, errors.join(' | '));
    check('the call itself was not disturbed: 3 calls connected through the stand-in', connects === 3, String(connects));
    await browser.close();
    provider.close();
    console.log(failures === 0 ? 'ALL PASS' : failures + ' FAILURE(S)');
    process.exit(failures === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(2); });
