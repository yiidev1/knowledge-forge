/*
 * AI Order Training — Start Training with the floating AI Customer panel, in HEADED Chrome (Document
 * Picture-in-Picture needs a real window). Nothing paid and nothing reaches OpenAI: the server's voice
 * provider base URL points at a stand-in run by THIS script (AI_TRAINING_REALTIME_BASE_URL), which answers
 * the call with a local FAKE voice peer (a second RTCPeerConnection with a tone and a data channel that sends
 * the voice engine's events). The whole server path runs: connect → call number → heartbeats → call-done.
 * Real voice: voice-latency.js, with the owner's approval only. Synthetic fixture, test database.
 *
 *   KF_FIXTURES=$(DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-voice.php)
 *   server: DB_NAME=knowledge_forge_test ORDER_TESTING_DEMO_ORDERS_DIR=$KF_DEMO_DIR OPENAI_API_KEY=sk-local-test \
 *     AI_TRAINING_REALTIME_BASE_URL=http://127.0.0.1:8098/v1 AI_TRAINING_CALL_STALE_SECONDS=12 php -S 127.0.0.1:8080 -t public public/index.php
 *   (cd tests/E2E && KF_FIXTURES=... KF_DEMO_DIR=... node ai-training-panel.js)
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const http = require('http');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const DEMO_DIR = process.env.KF_DEMO_DIR;
const SHOTS = process.env.KF_SHOTS || '';
const DB = process.env.KF_TEST_DB || 'knowledge_forge_test';
const S = fx.store;
const O = fx.order;
const P = fx.pickupOrder;
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + detail + ']')); if (!ok) failures++; };
const pip = (p) => p.evaluate(() => { const w = window.documentPictureInPicture && window.documentPictureInPicture.window; return w ? w.document.body.innerText : null; });
const pipClick = (p, text) => p.evaluate((t) => { const w = window.documentPictureInPicture.window; const b = [...w.document.querySelectorAll('button')].find((x) => x.textContent.includes(t)); if (b) { b.click(); return true; } return false; }, text);
const shot = async (p, name) => { if (!SHOTS) return; await p.screenshot({ path: path.join(SHOTS, name + '.png') }); };
const closeOrder58Tabs = async (browser, keep) => {
    for (const t of browser.targets()) {
        if (t.type() === 'page' && /order58\.com/.test(t.url())) { const tp = await t.page(); if (tp && tp !== keep) await tp.close(); }
    }
};
const startTraining = async (browser, p, selector) => {
    await p.click(selector);
    await wait(1500);
    if (!(await p.evaluate(() => !!window.__aotPanel && window.__aotPanel.state() !== 'closed'))) { await p.click(selector); }
    await wait(3000);
    const urls = browser.targets().filter((t) => t.type() === 'page').map((t) => t.url());
    await closeOrder58Tabs(browser, p);
    await p.bringToFront();
    return urls;
};
const demoFile = (order, demoId, mtimeSecondsAgo) => {
    const now = Math.floor(Date.now() / 1000);
    const demo = Object.assign({}, fx.demoTemplate, { id: demoId, is_test: 1, created_at: now - (mtimeSecondsAgo || 0), updated_at: now - (mtimeSecondsAgo || 0) });
    demo.items = (fx.demoTemplate.items || []).map((i) => Object.assign({}, i, { order_id: demoId }));
    const file = path.join(DEMO_DIR, order + '-' + demoId + '.json');
    fs.writeFileSync(file, JSON.stringify(demo));
    if (mtimeSecondsAgo) { const t = new Date(Date.now() - mtimeSecondsAgo * 1000); fs.utimesSync(file, t, t); }
    return path.basename(file);
};
async function status(p, attempt) {
    return p.evaluate(async (u) => { const r = await fetch(u, { headers: { Accept: 'application/json' } }); return { code: r.status, body: await r.json().catch(() => ({})) }; }, '/ai-training/session/' + attempt + '/status');
}

(async () => {
    fs.rmSync(DEMO_DIR, { recursive: true, force: true });
    fs.mkdirSync(DEMO_DIR, { recursive: true });
    // No --window-size: Chrome applies it to EVERY new window, so the floating panel would open at that size
    // (1500×1000, mostly off-screen). The page size is set with setViewport instead.
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
    const p = (await browser.pages())[0] || await browser.newPage();
    // The fake voice peer: answers the panel's /connect offer, plays a tone on demand and sends engine events.
    const peer = await browser.newPage();
    await peer.evaluate(() => {
        window.sent = [];
        window.makeAnswer = async (offerSdp) => {
            const pc = new RTCPeerConnection();
            const ctx = new AudioContext();
            const osc = ctx.createOscillator();
            const gain = ctx.createGain();
            gain.gain.value = 0;
            const dest = ctx.createMediaStreamDestination();
            osc.connect(gain); gain.connect(dest); osc.start();
            window.fake = { pc, gain, dc: null };
            dest.stream.getAudioTracks().forEach((t) => pc.addTrack(t, dest.stream));
            pc.ondatachannel = (e) => { window.fake.dc = e.channel; e.channel.onmessage = (m) => { try { const ev = JSON.parse(m.data); window.sent.push({ t: Date.now(), type: ev.type, text: (ev.response && ev.response.instructions) || '', bare: ev.type === 'response.create' && !ev.response, callId: (ev.item && ev.item.call_id) || '', output: (ev.item && ev.item.type === 'function_call_output' && ev.item.output) || '' }); } catch (x) { /* */ } }; };
            await pc.setRemoteDescription({ type: 'offer', sdp: offerSdp });
            await pc.setLocalDescription(await pc.createAnswer());
            await new Promise((r) => { if (pc.iceGatheringState === 'complete') { r(); return; } pc.addEventListener('icegatheringstatechange', () => { if (pc.iceGatheringState === 'complete') r(); }); setTimeout(r, 3000); });
            return pc.localDescription.sdp;
        };
        window.emit = (ev) => { const dc = window.fake && window.fake.dc; if (!dc || dc.readyState !== 'open') return false; dc.send(JSON.stringify(ev)); return true; };
        window.voice = (on) => { window.fake.gain.gain.value = on ? 0.6 : 0; };
    });
    // The voice provider stand-in the SERVER talks to (never OpenAI): a client secret, then the call answered by
    // the fake peer. An offer marked "o=- 1 1" is refused, as a provider that never answered.
    let connects = 0;
    const provider = http.createServer((req, res) => {
        let body = '';
        req.on('data', (d) => { body += d; });
        req.on('end', async () => {
            if (req.url.endsWith('/realtime/client_secrets')) { res.writeHead(200, { 'Content-Type': 'application/json' }); res.end(JSON.stringify({ value: 'ek_local_test' })); return; }
            if (req.url.endsWith('/realtime/calls')) {
                if (body.includes('o=- 1 1 ')) { res.writeHead(500); res.end(); return; }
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
    await p.bringToFront();
    await p.setViewport({ width: 1480, height: 900 });
    const errors = [];
    p.on('pageerror', (e) => errors.push(e.message));
    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', fx.admin);
    await p.type('input[name="password"]', fx.adminPassword);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    const listing = '/ai-training?store=' + S;
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    check('the listing allows the microphone (for the panel) and supports the panel', await p.evaluate(() => document.featurePolicy.allowsFeature('microphone') && 'documentPictureInPicture' in window && window.isSecureContext));

    console.log('1. Start Training opens the panel and the Practice Order and connects the call by itself — the listing stays:');
    const btn = (o) => 'form[action$="/' + o + '/train"] button';
    const tabs = await startTraining(browser, p, btn(O));
    const attempt = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    const autoLive = await (async () => { for (let i = 0; i < 40; i++) { if (await p.evaluate(() => window.__aotPanel && window.__aotPanel.state() === 'live')) return true; await wait(200); } return false; })();
    const text = await pip(p);
    check('one press: a compact floating AI Customer panel that connects the call by itself — orb, one status, Finish Training, no Start Call', autoLive && connects === 1 && !!text && /AI Customer/.test(text) && /Ready for conversation/.test(text) && /Finish Training/.test(text) && !/Start Call|Connect call|Order #|Delivery|Customer speaking|Volume|Not started|Cancel Training|Open Practice Order/.test(text), connects + ' / ' + (text || '').replace(/\s+/g, ' ').slice(0, 140));
    const shape = await p.evaluate(() => { const w = window.documentPictureInPicture.window; const d = w.document; return { w: w.innerWidth, h: w.innerHeight, orb: !!d.querySelector('canvas.aot-pip__orb'), svg: d.querySelectorAll('button svg').length, emoji: [...d.querySelectorAll('button')].some((b) => /[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/u.test(b.textContent)), menu: (d.querySelector('.aot-pip__menu') || {}).textContent || '' }; });
    check('about 320×360, an orb, SVG icons (no emoji) and the rest in the ⋯ menu (order, conversation, Practice Order, Cancel)', shape.w >= 300 && shape.w <= 360 && shape.h >= 290 && shape.h <= 420 && shape.orb && shape.svg >= 5 && !shape.emoji && /Order #8501/.test(shape.menu) && /Show conversation/.test(shape.menu) && /Open Practice Order/.test(shape.menu) && /Cancel Training/.test(shape.menu), JSON.stringify(Object.assign({}, shape, { menu: shape.menu.slice(0, 80) })));
    check('…the Practice Order opened in a new tab at the server-built Order58 address', tabs.some((u) => u === 'https://aot-voice-e2e.order58.com/admin/demo/order/make/8501-5165550142'), tabs.join(' | '));
    check('…and the listing stayed in its own tab', new URL(p.url()).pathname + new URL(p.url()).search === listing);
    check('the session exists once, with its Practice Order linked and the real customer (scenario v2)', !!attempt && sql("SELECT CONCAT_WS('|', status, practice_attempt_id IS NOT NULL, JSON_UNQUOTE(JSON_EXTRACT(scenario_json,'$.version')), JSON_UNQUOTE(JSON_EXTRACT(scenario_json,'$.name')), JSON_UNQUOTE(JSON_EXTRACT(scenario_json,'$.payment'))) FROM ai_training_attempts WHERE public_id='" + attempt + "'") === 'OPEN|1|2|Jamie Carter|credit card', attempt);
    await shot(p, 'panel-listing-behind');

    const row1 = await p.evaluate((o) => { const tr = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); return { label: tr.querySelector('[data-aot-train-label]').textContent.trim(), stage: (tr.querySelector('[data-aot-stage]') || {}).textContent || '' }; }, O);
    const rowShape = await p.evaluate((o) => { const tr = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); const n = tr.querySelector('[data-aot-train-note]'); return { note: n ? n.textContent.trim() : '', height: Math.round(tr.getBoundingClientRect().height) }; }, O);
    check('the row behind the panel offers Continue Training and says In Progress — the call is counted once', row1.label === 'Continue Training' && row1.stage === 'In Progress' && sql("SELECT CONCAT_WS('|', call_started_at IS NOT NULL, status, JSON_EXTRACT(state_json, '$.connects')) FROM ai_training_attempts WHERE public_id='" + attempt + "'") === '1|OPEN|1', JSON.stringify(row1));
    check('…and stays compact: no sentence about the floating window under the button', rowShape.note === '' && rowShape.height < 110, JSON.stringify(rowShape));

    console.log('2. Duplicates are prevented:');
    await p.click(btn(P));
    await wait(800);
    const refusedNote = await p.evaluate(() => (document.querySelector('[data-aot-train-note]') || {}).textContent || '');
    check('a second Start Training while the panel is open is refused with a short note (no second session, no second call)', refusedNote.includes('Finish or cancel the open training first') && sql("SELECT COUNT(*) FROM ai_training_attempts WHERE account_id=" + S + " AND status='OPEN'") === '1' && connects === 1, refusedNote);
    await wait(5500);
    check('…and the note clears itself', (await p.evaluate(() => (document.querySelector('[data-aot-train-note]') || {}).textContent || '')) === '');
    const again = await p.evaluate(async (u) => { const f = document.querySelector('form[action$="/8501/train"]'); const r = await fetch(f.action, { method: 'POST', body: new FormData(f), headers: { Accept: 'application/json' } }); return (await r.json()).attemptId; });
    check('starting the same order again resumes the same session', again === attempt, again);

    console.log('2b. The call: controls and the single status follow the voice engine\'s events (local fake voice peer, no OpenAI):');
    const ui = (q) => p.evaluate((q) => { const d = window.documentPictureInPicture.window.document; const b = d.querySelector(q); return b ? { hidden: b.hidden || !!b.closest('[hidden]'), text: b.textContent.trim(), label: b.getAttribute('aria-label') || '', off: b.classList.contains('is-off') } : null; }, q);
    const press = (q) => p.evaluate((q) => { const b = window.documentPictureInPicture.window.document.querySelector(q); if (b) b.click(); return !!b; }, q);
    const panelStatus = () => p.evaluate(() => window.__aotPanel.status());
    const until = async (fn, ms) => { const end = Date.now() + (ms || 8000); let v; while (Date.now() < end) { v = await fn(); if (v) return v; await wait(200); } return v; };
    const live = await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'));
    const s0 = await panelStatus();
    const sent = await peer.evaluate(() => window.sent);
    const hello = sent.filter((e) => e.type === 'response.create');
    check('the call connected by itself (one /connect, answered locally); the employee speaks first — the panel sent no opening reply', !!live && connects === 1 && ['Ready for conversation', 'Listening…', 'Speaking…'].includes(s0.text) && !hello.some((e) => e.text === ''), connects + ' / ' + s0.text + ' / ' + JSON.stringify(hello));
    check('…and after a few silent seconds the customer was asked to say only "Hello?" — once', hello.length === 1 && /Say only a short, natural "Hello\?"/.test(hello[0].text), JSON.stringify(hello).slice(0, 200));
    const inCall = { mute: await ui('[aria-label="Mute microphone"]'), end: await ui('[aria-label="End call"]'), speaker: await ui('[aria-label="Volume"]'), start: await ui('.aot-pip__start'), timer: await ui('.aot-pip__timer') };
    check('during the call: mute, red End Call, speaker and the call time — and no Start Call', inCall.mute && !inCall.mute.hidden && inCall.end && !inCall.end.hidden && inCall.speaker && !inCall.speaker.hidden && inCall.start.hidden && !inCall.timer.hidden, JSON.stringify(inCall).slice(0, 160));
    await peer.evaluate(() => { window.voice(true); window.emit({ type: 'output_audio_buffer.started' }); window.emit({ type: 'response.output_item.added', item: { type: 'message', id: 'm1' } }); window.emit({ type: 'response.output_audio_transcript.done', item_id: 'm1', transcript: 'Hi, I would like to place an order for pickup.' }); });
    await wait(900);
    const speaking = { s: await panelStatus(), level: await p.evaluate(() => window.__aotPanel.aiLevel()) };
    check('the voice engine says the customer speaks → Speaking…, and the orb hears real audio', speaking.s.text === 'Speaking…' && speaking.level > 0.01, speaking.s.text + ' level=' + speaking.level.toFixed(3));
    await peer.evaluate(() => { window.voice(false); window.emit({ type: 'output_audio_buffer.stopped' }); });
    await wait(300);
    const afterAi = (await panelStatus()).text;
    await peer.evaluate(() => window.emit({ type: 'input_audio_buffer.speech_started' }));
    await wait(300);
    const userTalks = (await panelStatus()).text;
    await peer.evaluate(() => window.emit({ type: 'input_audio_buffer.speech_stopped' }));
    await wait(300);
    const thinking = (await panelStatus()).text;
    check('customer done → Listening…; trainee speaks → Listening…; trainee stops → Thinking…', afterAi === 'Listening…' && userTalks === 'Listening…' && thinking === 'Thinking…', [afterAi, userTalks, thinking].join(' | '));
    await press('[aria-label="Mute microphone"]');
    const muted = await ui('[aria-label="Unmute microphone"]');
    await press('[aria-label="Unmute microphone"]');
    const unmuted = await ui('[aria-label="Mute microphone"]');
    check('Mute and Unmute switch the microphone button (icon and label)', !!muted && muted.off && !!unmuted && !unmuted.off);

    console.log('2c. An AI hang-up that does not fit the conversation gets one check (its next request is final), and an address part gets typing time:');
    const sentFrom = async () => peer.evaluate(() => window.sent.length);
    const sentSince = (n) => peer.evaluate((k) => window.sent.slice(k), n);
    let mark = await sentFrom();
    // The reported call: "Bye, thank you" + end_call before any order (no Practice Order file exists yet).
    await peer.evaluate(() => {
        window.emit({ type: 'response.created', response: { id: 'rb1' } });
        window.emit({ type: 'response.output_item.added', item: { type: 'message', id: 'mb1' } });
        window.emit({ type: 'response.output_audio_transcript.done', item_id: 'mb1', transcript: 'Bye, thank you.' });
        window.emit({ type: 'response.done', response: { id: 'rb1', status: 'completed', output: [{ type: 'message', id: 'mb1' }, { type: 'function_call', name: 'end_call', call_id: 'eb1', arguments: '{"reason":"employee_asked"}' }] } });
    });
    await wait(2500);
    let since = await sentSince(mark);
    const refusedOut = since.find((e) => e.type === 'conversation.item.create' && e.callId === 'eb1');
    const refusal = refusedOut ? JSON.parse(refusedOut.output) : {};
    const asked = since.filter((e) => e.type === 'response.create');
    check('an AI hang-up before any order (the reported early "Bye, thank you") gets a check: the call stays live, the microphone on', (await p.evaluate(() => window.__aotPanel.state())) === 'live' && !!(await ui('[aria-label="Mute microphone"]')) && sql("SELECT call_status FROM ai_training_attempts WHERE public_id='" + attempt + "'") === 'IN_CALL', await p.evaluate(() => window.__aotPanel.state()));
    check('…the check (OpenAI\'s own words) goes back as end_call\'s result and ONE plain reply is asked for — nothing shown to the trainee', refusal.ok === false && refusal.call_continues === true && /^Not hung up yet — check first/.test(refusal.message || '') && !/has not been placed/.test(refusal.message || '') && asked.length === 1 && asked[0].bare && !/check first/.test((await pip(p)) || ''), JSON.stringify(refusal).slice(0, 120) + ' asked=' + asked.length);
    // The customer goes on with its order (the employee answers) — the call continues normally.
    await peer.evaluate(() => { window.emit({ type: 'input_audio_buffer.speech_started' }); window.emit({ type: 'input_audio_buffer.speech_stopped' }); });
    await wait(600);
    // The delivery address in parts: "61 Test Avenue" (audio), then wait_for_typing.
    mark = await sentFrom();
    await peer.evaluate(() => {
        window.voice(true);
        window.emit({ type: 'response.created', response: { id: 'ra1' } });
        window.emit({ type: 'output_audio_buffer.started' });
        window.emit({ type: 'response.done', response: { id: 'ra1', status: 'completed', output: [{ type: 'message', id: 'ma1' }, { type: 'function_call', name: 'wait_for_typing', call_id: 'wt1', arguments: '{}' }] } });
    });
    await wait(900);
    await peer.evaluate(() => { window.voice(false); window.emit({ type: 'output_audio_buffer.stopped' }); });
    const heardAt = Date.now();
    const goOn = await until(async () => (await sentSince(mark)).find((e) => e.callId === 'wt1'), 7000);
    const typedMs = Date.now() - heardAt;
    since = await sentSince(mark);
    check('after an address part: about 3 s of typing time once it has been heard, then "go on" and the next part is asked for', !!goOn && JSON.parse(goOn.output).go_on === true && typedMs >= 2600 && typedMs <= 4800 && since.filter((e) => e.bare).length === 1, typedMs + ' ms ' + (goOn ? goOn.output : '-'));
    // The employee speaks during the next pause: the wait ends at once, and no next part is asked for over them.
    mark = await sentFrom();
    await peer.evaluate(() => window.emit({ type: 'response.done', response: { id: 'ra2', status: 'completed', output: [{ type: 'message', id: 'ma2' }, { type: 'function_call', name: 'wait_for_typing', call_id: 'wt2', arguments: '{}' }] } }));
    await wait(1000);
    await peer.evaluate(() => window.emit({ type: 'input_audio_buffer.speech_started' }));
    const stopped = await until(async () => (await sentSince(mark)).find((e) => e.callId === 'wt2'), 1500);
    await peer.evaluate(() => window.emit({ type: 'input_audio_buffer.speech_stopped' }));
    await wait(3500);
    since = await sentSince(mark);
    check('…the employee speaks during the typing time: answered "do not go on" at once, and no next part is asked for', !!stopped && JSON.parse(stopped.output).go_on === false && since.filter((e) => e.bare).length === 0, stopped ? stopped.output : '-');
    await press('[aria-label="End call"]');
    await wait(1200);
    const ended = { s: await panelStatus(), again: await ui('.aot-pip__start'), timer: await ui('.aot-pip__timer'), mute: await ui('[aria-label="Mute microphone"]') };
    const saved = sql("SELECT CONCAT_WS('|', call_status, JSON_SEARCH(transcript_json, 'one', 'Hi, I would like to place an order for pickup.') IS NOT NULL, call_started_at IS NOT NULL, JSON_EXTRACT(state_json, '$.connects')) FROM ai_training_attempts WHERE public_id='" + attempt + "'");
    check('End Call → Call ended, the final duration and Call Again (the conversation is saved)', ended.s.text === 'Call ended' && /Call Again/.test(ended.again.text) && !ended.again.hidden && /^\d\d:\d\d$/.test(ended.timer.text) && !ended.timer.hidden && ended.mute.hidden && saved === 'ENDED|1|1|1', JSON.stringify(ended.s) + ' ' + ended.timer.text + ' ' + saved);
    check('…recorded as the trainee\'s own hang-up — the refused AI goodbye never ended or completed anything', sql("SELECT CONCAT_WS('|', status, call_end_reason) FROM ai_training_attempts WHERE public_id='" + attempt + "'") === 'OPEN|manual', sql("SELECT CONCAT_WS('|', status, call_end_reason) FROM ai_training_attempts WHERE public_id='" + attempt + "'"));
    await pipClick(p, 'Call Again');
    const live2 = await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'));
    check('Call Again connects once more — never two calls at once', !!live2 && connects === 2, String(connects));
    // The employee insists on ending the call: checked once, the customer's next hang-up is final — never kept on the line.
    await peer.evaluate(() => window.emit({ type: 'response.done', response: { id: 'rf1', status: 'completed', output: [{ type: 'message', id: 'mf1' }, { type: 'function_call', name: 'end_call', call_id: 'ef1', arguments: '{"reason":"employee_asked"}' }] } }));
    await wait(1800);
    const afterCheck = await p.evaluate(() => window.__aotPanel.state());
    await peer.evaluate(() => window.emit({ type: 'response.done', response: { id: 'rf2', status: 'completed', output: [{ type: 'function_call', name: 'end_call', call_id: 'ef2', arguments: '{"reason":"employee_asked"}' }] } }));
    const endedByCustomer = await until(() => p.evaluate(() => window.__aotPanel.state() === 'ended'), 8000);
    await wait(1200);
    check('the employee insists: one check, then the customer\'s next hang-up ends the call (employee_asked) — the training stays open', afterCheck === 'live' && !!endedByCustomer && sql("SELECT CONCAT_WS('|', status, call_end_reason) FROM ai_training_attempts WHERE public_id='" + attempt + "'") === 'OPEN|employee_asked', afterCheck + ' / ' + sql("SELECT CONCAT_WS('|', status, call_end_reason) FROM ai_training_attempts WHERE public_id='" + attempt + "'"));
    await press('[aria-label="End call"]');
    await wait(800);
    await shot(p, 'panel-call-ended');

    console.log('3. The light check only ever looks at file names, and only new files for THIS order count:');
    let st = await status(p, attempt);
    check('no file yet: nothing to check', st.code === 200 && st.body.files.length === 0 && st.body.status === 'OPEN', JSON.stringify(st.body));
    demoFile(P, 77001, 0);
    demoFile(O, 77002, 7200);
    st = await status(p, attempt);
    check('a file for another order, and an old file for this order, are ignored', st.body.files.length === 0, JSON.stringify(st.body.files));
    const importsBefore = sql('SELECT COUNT(*) FROM order_testing_demo_orders WHERE store_source_id=' + S);
    await p.evaluate(() => window.__aotPanel.pollNow());
    await wait(800);
    check('…and polling them imports nothing', sql('SELECT COUNT(*) FROM order_testing_demo_orders WHERE store_source_id=' + S) === importsBefore);
    check('the listing tab was never navigated by the check', new URL(p.url()).pathname === '/ai-training');

    console.log('4. A NEW file for this order → the existing import, match and score, once:');
    // The trainee is in the Order58 tab (here: another tab in front), as when they submit the order.
    await peer.bringToFront();
    await wait(300);
    const fresh = demoFile(O, fx.demoId, 0);
    st = await status(p, attempt);
    check('the new file is reported by name', st.body.files.includes(fresh), JSON.stringify(st.body.files));
    await p.evaluate(() => window.__aotPanel.pollNow());
    for (let i = 0; i < 20 && (await p.evaluate(() => window.__aotPanel.training())) !== 'COMPLETED'; i++) await wait(500);
    const done = await pip(p);
    const row = sql("SELECT CONCAT_WS('|', status, score IS NOT NULL, demo_order_id IS NOT NULL, finished_at IS NOT NULL) FROM ai_training_attempts WHERE public_id='" + attempt + "'");
    check('the training completed automatically with the existing scoring; the panel offers ONE View Result', row === 'COMPLETED|1|1|1' && /Training completed/i.test(done || '') && /Your score: \d/.test(done || '') && /View Result/.test(done || ''), row + ' / ' + (done || '').replace(/\s+/g, ' ').slice(0, 200));
    await wait(1800);
    check('while the listing tab is behind the Order58 tab it is not navigated (a page cannot bring its own tab forward)', new URL(p.url()).pathname === '/ai-training', new URL(p.url()).pathname);
    const score = sql("SELECT score FROM ai_training_attempts WHERE public_id='" + attempt + "'");
    // The Score column exists on the agent/trainee listing only; there the panel fills it in place.
    const cell = await p.evaluate((o) => { const r = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); const c = r.querySelector('[data-aot-score]'); return c ? c.textContent.trim() : null; }, O);
    check('the staff listing behind the panel is unchanged (no Score column there); an agent listing would show ' + (+score) + '%', cell === null, String(cell));
    await p.evaluate(() => window.__aotPanel.pollNow());
    const fin = await p.evaluate(async (u) => { const f = document.querySelector('input[name="_csrf"]'); const r = await fetch(u, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': f.value } }); return r.json(); }, '/ai-training/session/' + attempt + '/finish');
    check('a later poll or a manual Finish never scores twice (same score, one demo order)', fin.status === 'COMPLETED' && String(fin.score) === String(+score) && sql('SELECT COUNT(*) FROM order_testing_demo_orders WHERE store_source_id=' + S + ' AND matched_attempt_id IS NOT NULL') === '1', JSON.stringify(fin));
    await shot(p, 'panel-completed-listing');
    const resultUrl = '/ai-training/attempt/' + attempt + '/result';
    // Coming back to the listing tab opens the result by itself (no click on View Result needed).
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0', timeout: 15000 }), p.bringToFront()]);
    check('back on the listing tab, the result opens automatically in that same tab — once', new URL(p.url()).pathname === resultUrl && !!(await p.$('.ot-books')) && sql('SELECT COUNT(*) FROM ai_training_attempts WHERE public_id=\'' + attempt + '\' AND status=\'COMPLETED\'') === '1', new URL(p.url()).pathname);
    await shot(p, 'result-opened-automatically');

    console.log('5. Manual Finish, ambiguity and Cancel on the pickup order:');
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await startTraining(browser, p, btn(P));
    const attempt2 = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'));
    await pipClick(p, 'Finish Training');
    await wait(300);
    await pipClick(p, 'End call and finish?');
    await wait(2500);
    check('manual Finish with nothing submitted says so and does not complete', /Waiting for your Practice Order|nothing submitted/i.test(await pip(p)) && sql("SELECT status FROM ai_training_attempts WHERE public_id='" + attempt2 + "'") === 'AWAITING');
    // Somebody else practising the same order at the same moment: the arriving order cannot be attributed.
    sql("INSERT INTO order_testing_attempts (public_id, store_source_id, source_order_id, initiated_by_type, initiated_by_id, status, started_at, expires_at, created_at, updated_at) VALUES (REPLACE(UUID(),'-',''), " + S + ', ' + P + ", 'AGENT', 987650001, 'STARTED', UTC_TIMESTAMP() - INTERVAL 1 MINUTE, UTC_TIMESTAMP() + INTERVAL 1 HOUR, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    const tpl = fx.demoTemplate;
    fx.demoTemplate = Object.assign({}, tpl, { id: P, type: 'take-out' });
    demoFile(P, 77003, 0);
    fx.demoTemplate = tpl;
    await p.evaluate(() => window.__aotPanel.pollNow());
    await wait(3000);
    const amb = sql("SELECT status FROM ai_training_attempts WHERE public_id='" + attempt2 + "'");
    check('an order that cannot be attributed to THIS practice (two practising) never completes the training', amb !== 'COMPLETED' && /Needs attention|could not be linked|another practice/i.test(await pip(p)), amb);
    await pipClick(p, 'Cancel Training');
    await wait(300);
    await pipClick(p, 'Press again to cancel');
    await wait(1500);
    check('Cancel Training cancels it', sql("SELECT status FROM ai_training_attempts WHERE public_id='" + attempt2 + "'") === 'CANCELLED' && /cancelled/i.test(await pip(p)));
    await p.evaluate(() => window.documentPictureInPicture.window && window.documentPictureInPicture.window.close());
    await wait(500);

    console.log('6. Closing the panel mid-training leaves Continue Training, which brings it back without a second session or call:');
    sql("DELETE FROM order_testing_attempts WHERE store_source_id=" + S + " AND initiated_by_id=987650001");
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await startTraining(browser, p, btn(P));
    await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'));
    const openRow = await p.evaluate((o) => { const tr = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); const n = tr.querySelector('[data-aot-train-note]'); return { note: n ? n.textContent.trim() : '', label: tr.querySelector('[data-aot-train-label]').textContent.trim() }; }, P);
    check('while the panel is open the row stays compact: Continue Training (which shows the panel), no sentence', openRow.note === '' && openRow.label === 'Continue Training', JSON.stringify(openRow));
    const closedAttempt = await p.evaluate(() => window.__aotPanel.attempt());
    const counts = () => sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM ai_training_attempts WHERE account_id=" + S + " AND status IN ('OPEN','AWAITING')), (SELECT COUNT(*) FROM order_testing_attempts WHERE store_source_id=" + S + " AND status='STARTED'))");
    const before6 = counts();
    await p.evaluate(() => window.documentPictureInPicture.window.close());
    await wait(1200);
    const back = await p.evaluate((o) => { const tr = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); const n = tr.querySelector('[data-aot-train-note]'); return { note: n ? n.textContent.trim() : '', label: tr.querySelector('[data-aot-train-label]').textContent.trim(), stage: (tr.querySelector('[data-aot-stage]') || {}).textContent || '', links: tr.querySelectorAll('[data-aot-train-note] a, [data-aot-train-note] button').length }; }, P);
    check('closing the panel ends the call and leaves only Continue Training and a compact status (no "panel was closed" sentence or links)', back.note === '' && back.links === 0 && back.label === 'Continue Training' && back.stage === 'Incomplete' && sql("SELECT call_status FROM ai_training_attempts WHERE public_id='" + closedAttempt + "'") === 'ENDED', JSON.stringify(back));
    const connectsBefore6 = connects;
    await p.click(btn(P));
    await wait(3000);
    await closeOrder58Tabs(browser, p);
    await p.bringToFront();
    const reopened = await p.evaluate(() => ({ attempt: window.__aotPanel && window.__aotPanel.attempt(), state: window.__aotPanel && window.__aotPanel.state(), text: window.documentPictureInPicture.window ? window.documentPictureInPicture.window.document.body.textContent : '' }));
    check('Continue Training brings back the SAME training (no new session, no second Practice Order, and no call by itself — Call Again is offered)', reopened.attempt === closedAttempt && reopened.state !== 'live' && connects === connectsBefore6 && /Call Again/.test(reopened.text) && /Open Practice Order/.test(reopened.text) && counts() === before6, closedAttempt + ' / ' + before6 + ' → ' + counts() + ' / connects ' + connectsBefore6 + ' → ' + connects + ' / ' + reopened.state);
    await shot(p, 'panel-reopened');
    await p.evaluate(() => window.documentPictureInPicture.window.close());
    await wait(500);

    console.log('7. Without Picture-in-Picture the existing session page is used:');
    const plain = await browser.newPage();
    await plain.evaluateOnNewDocument(() => { delete window.documentPictureInPicture; });
    await plain.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await Promise.all([plain.waitForNavigation({ waitUntil: 'networkidle0' }), plain.click(btn(P))]);
    check('Start Training falls back to the existing session page in the same tab', /\/ai-training\/session\/[0-9a-f]{32}$/.test(new URL(plain.url()).pathname) && !!(await plain.$('[data-call-start]')), new URL(plain.url()).pathname);
    await plain.close();

    console.log('7b. A page made "secure" only by Chrome\'s insecure-origin flag never asks for the panel (the reported bug):');
    // http://knowledge-forge.local is mapped to this test server; the flag makes it report isSecureContext,
    // exactly like the owner's Chrome. Before the fix the press asked for the floating window there, Chrome
    // never finished it (the page stalled) and only the Practice Order tab appeared.
    for (const flagged of [true, false]) {
        const b2 = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream',
            '--host-resolver-rules=MAP knowledge-forge.local 127.0.0.1:8080 , MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'].concat(flagged ? ['--unsafely-treat-insecure-origin-as-secure=http://knowledge-forge.local'] : []) });
        try {
            const q = (await b2.pages())[0];
            await q.goto('http://knowledge-forge.local/login', { waitUntil: 'networkidle0' });
            await q.type('input[name="username"]', fx.admin);
            await q.type('input[name="password"]', fx.adminPassword);
            await Promise.all([q.waitForNavigation({ waitUntil: 'networkidle0' }), q.click('form button[type="submit"]')]);
            await q.goto('http://knowledge-forge.local' + listing, { waitUntil: 'networkidle0' });
            const secure = await q.evaluate(() => window.isSecureContext);
            await q.evaluate(() => { window.__asked = 0; if (window.documentPictureInPicture) { const o = window.documentPictureInPicture.requestWindow.bind(window.documentPictureInPicture); window.documentPictureInPicture.requestWindow = function (x) { window.__asked++; return o(x); }; } });
            const nav = await Promise.all([q.waitForNavigation({ waitUntil: 'networkidle0', timeout: 15000 }).then(() => true, () => false), q.click(btn(P))]).then((r) => r[0]);
            const here = await q.evaluate(() => ({ path: location.pathname, note: (document.querySelector('[data-session-note]') || {}).textContent || '', hidden: (document.querySelector('[data-session-note]') || {}).hidden }));
            const tabs = b2.targets().filter((t) => t.type() === 'page').map((t) => t.url());
            check('http://knowledge-forge.local ' + (flagged ? 'WITH the flag (secure=' + secure + ')' : 'without the flag (secure=' + secure + ')') + ': no floating window is requested, no Practice Order tab opens alone, and the training page explains why',
                nav && /\/ai-training\/session\/[0-9a-f]{32}$/.test(here.path) && !here.hidden && /needs a secure address/.test(here.note) && !tabs.some((u) => /order58\.com/.test(u)),
                here.path + ' | ' + here.note.slice(0, 90) + ' | tabs=' + tabs.length);
            if (flagged) { await q.screenshot({ path: SHOTS ? path.join(SHOTS, 'fallback-explained.png') : '/dev/null' }).catch(() => {}); }
        } finally {
            await b2.close();
        }
    }

    console.log('9. The listing follows the lifecycle (after a reload — server-rendered), and Resume reuses the session:');
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    const cells = (o) => p.evaluate((o) => { const tr = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); return { label: tr.querySelector('[data-aot-train-label]').textContent.trim(), stage: (tr.querySelector('[data-aot-stage]') || {}).textContent || '', results: (tr.querySelector('[data-aot-results]') || {}).textContent.trim() }; }, o);
    const cO = await cells(O);
    check('completed order: Train Again · Completed, View Results (1) — one result', cO.label === 'Train Again' && cO.stage === 'Completed' && cO.results === 'View Results (1)', JSON.stringify(cO));
    const cP6 = await cells(P);
    // Two counted attempts on this order: the one cancelled in step 5 (its call had started) and this one.
    check('a training whose call ended without an order: Continue Training · Incomplete, and View Attempts (2)', cP6.label === 'Continue Training' && cP6.stage === 'Incomplete' && cP6.results === 'View Attempts (2)', JSON.stringify(cP6));
    // A never-called draft for the next checks (the call-ended training above is removed from the test data).
    sql("DELETE FROM ai_training_attempts WHERE account_id=" + S + ' AND source_order_id=' + P);
    await p.evaluate(async (o) => { const f = document.querySelector('form[action$="/' + o + '/train"]'); await fetch(f.action, { method: 'POST', body: new FormData(f), headers: { Accept: 'application/json' } }); }, P);
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    const cP = await cells(P);
    const pOpen = () => sql("SELECT CONCAT_WS('|', COUNT(*), MIN(public_id)) FROM ai_training_attempts WHERE account_id=" + S + ' AND source_order_id=' + P + " AND status IN ('OPEN','AWAITING')");
    const pBefore = pOpen();
    check('an open draft (never called): Start Training with no label, and — in Results (a draft is not an attempt)', cP.label === 'Start Training' && cP.stage === '' && cP.results === '—' && pBefore.startsWith('1|'), JSON.stringify(cP) + ' ' + pBefore);
    const twice = await p.evaluate(async (o) => { const f = document.querySelector('form[action$="/' + o + '/train"]'); const go = () => fetch(f.action, { method: 'POST', body: new FormData(f), headers: { Accept: 'application/json' } }).then((r) => r.json()); const [a, b] = await Promise.all([go(), go()]); return [a.attemptId, b.attemptId, a.stage]; }, P);
    check('two Start Training requests at once resume the SAME session (one open row in the database)', twice[0] === twice[1] && pOpen() === pBefore && pBefore.endsWith('|' + twice[0]) && twice[2] === 'READY', JSON.stringify(twice) + ' ' + pOpen());
    const failedCall = await p.evaluate(async (u) => { const t = document.querySelector('input[name="_csrf"]').value; const r = await fetch(u, { method: 'POST', body: 'v=0\r\no=- 1 1 IN IP4 127.0.0.1\r\n', headers: { 'Content-Type': 'application/sdp', 'X-CSRF-Token': t } }); return r.status; }, '/ai-training/session/' + twice[0] + '/connect');
    check('a call that fails to connect (the voice provider never answered) starts nothing: still a draft, nothing counted', failedCall === 502 && sql("SELECT CONCAT_WS('|', call_started_at IS NULL, call_status) FROM ai_training_attempts WHERE public_id='" + twice[0] + "'") === '1|NOT_STARTED', String(failedCall));
    await p.goto(BASE + '/ai-training/order/original/' + S + '/' + P + '/results', { waitUntil: 'networkidle0' });
    check('its results page lists no attempt — a draft is not history', /No training attempts yet/.test(await p.evaluate(() => document.body.innerText)));
    // Resume in a FRESH browser, as after closing and reopening Chrome (one browser opening many floating
    // windows in a row can stall Chrome itself — seen in long automated runs, not in the application).
    {
        const b3 = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
        try {
            const q = (await b3.pages())[0];
            await q.setViewport({ width: 1480, height: 900 });
            await q.goto(BASE + '/login', { waitUntil: 'networkidle0' });
            await q.type('input[name="username"]', fx.admin);
            await q.type('input[name="password"]', fx.adminPassword);
            await Promise.all([q.waitForNavigation({ waitUntil: 'networkidle0' }), q.click('form button[type="submit"]')]);
            await q.goto(BASE + listing, { waitUntil: 'networkidle0' });
            const connects9 = connects;
            await startTraining(b3, q, btn(P));
            const resumed = await q.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
            for (let i = 0; i < 30 && !(await q.evaluate(() => window.__aotPanel && window.__aotPanel.state() === 'live')); i++) await wait(200);
            const text9 = await pip(q);
            check('after a browser restart, Start Training on a never-called draft opens the panel on the same session (no new row) and connects its first call', !!resumed && pBefore.endsWith('|' + resumed) && pOpen() === pBefore && connects === connects9 + 1 && /Ready for conversation|Listening|Speaking/.test(text9 || ''), resumed + ' / ' + (text9 || '').replace(/\s+/g, ' ').slice(0, 80));
            await q.evaluate(() => window.__aotPanel.endCall());
            await wait(1500);
        } finally {
            await b3.close();
        }
    }

    console.log('10. Refresh, crash and a second window during a call — the database stays truthful:');
    {
        const row10 = () => sql("SELECT CONCAT_WS('|', status, call_status, IFNULL(call_end_reason,'-'), JSON_EXTRACT(state_json, '$.connects'), DATE_FORMAT(call_started_at, '%H:%i:%s')) FROM ai_training_attempts WHERE public_id='" + pBefore.split('|')[1] + "'");
        const launch = () => puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
        const signInTo = async (b) => { const q = (await b.pages())[0]; await q.setViewport({ width: 1480, height: 900 }); await q.goto(BASE + '/login', { waitUntil: 'networkidle0' }); await q.type('input[name="username"]', fx.admin); await q.type('input[name="password"]', fx.adminPassword); await Promise.all([q.waitForNavigation({ waitUntil: 'networkidle0' }), q.click('form button[type="submit"]')]); await q.goto(BASE + listing, { waitUntil: 'networkidle0' }); return q; };
        const liveIn = async (q) => { await q.evaluate(() => { const b = window.documentPictureInPicture.window.document.querySelector('.aot-pip__start'); if (b) b.click(); }); for (let i = 0; i < 40; i++) { if (await q.evaluate(() => window.__aotPanel && window.__aotPanel.state() === 'live')) return true; await wait(250); } return false; };
        const b4 = await launch();
        let q = await signInTo(b4);
        await startTraining(b4, q, btn(P));
        // Refresh during a call: the page's own hang-up records the call (sent with keepalive).
        const c1 = await liveIn(q);
        await peer.evaluate(() => { window.emit({ type: 'response.output_item.added', item: { type: 'message', id: 'r1' } }); window.emit({ type: 'response.output_audio_transcript.done', item_id: 'r1', transcript: 'Hello, this is a pickup order.' }); });
        await wait(800);
        // During a live call the listing asks "Leave site?" (beforeunload). A person refreshing answers it
        // ("Reload"); unanswered, the navigation never starts — which is what made this step time out.
        let leavePrompt = '';
        const answer = async (d) => { leavePrompt = d.type(); await d.accept(); };
        q.on('dialog', answer);
        await q.reload({ waitUntil: 'networkidle0' });
        q.off('dialog', answer);
        await wait(1500);
        const afterRefresh = row10();
        check('refreshing during a call asks "Leave site?" first (the call is protected from an accidental refresh)', leavePrompt === 'beforeunload', leavePrompt || 'no prompt');
        check('refreshing during a call ends that call properly (keepalive call-done): attempt still OPEN, started, 1 call', c1 && /^(OPEN|AWAITING)\|ENDED\|page_closed\|2\|/.test(afterRefresh), afterRefresh);
        const startedAt = afterRefresh.split('|')[4];
        // A crash during a call: the browser is killed — no call-done, no unload.
        await startTraining(b4, q, btn(P));
        const c2 = await liveIn(q);
        await peer.evaluate(() => { window.emit({ type: 'response.output_item.added', item: { type: 'message', id: 'r2' } }); window.emit({ type: 'response.output_audio_transcript.done', item_id: 'r2', transcript: 'Can I get two egg rolls?' }); });
        // Past one automatic check (10 s): it finds section 5's ambiguous Practice Order file and must NOT cut
        // the running call; meanwhile heartbeats (every 3 s here) keep the call live and save the line.
        await wait(11500);
        const stillLive = await q.evaluate(() => window.__aotPanel.state());
        const live = row10();
        // A second window may not start a second call while this one is really live (refused before any provider request).
        const before2 = connects;
        const busy = await q.evaluate(async (u) => { const t = document.querySelector('input[name="_csrf"]').value; const r = await fetch(u, { method: 'POST', body: 'v=0\r\no=- 9 9 IN IP4 127.0.0.1\r\n', headers: { 'Content-Type': 'application/sdp', 'X-CSRF-Token': t } }); return r.status; }, '/ai-training/session/' + pBefore.split('|')[1] + '/connect');
        check('a live call stays IN_CALL (call number 3) through an automatic check that found a non-matching order', c2 && stillLive === 'live' && /^(OPEN|AWAITING)\|IN_CALL\|.*\|3\|/.test(live), stillLive + ' ' + live);
        check('a second window\'s call is refused (409) without contacting the voice provider', busy === 409 && connects === before2, 'busy=' + busy);
        b4.process().kill('SIGKILL');
        await wait(2000);
        check('right after the crash the row still says IN_CALL (nothing is guessed early)', /^(OPEN|AWAITING)\|IN_CALL\|/.test(row10()), row10());
        await wait(14000); // past AI_TRAINING_CALL_STALE_SECONDS=12
        await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
        const shown = await cells(P);
        check('after the stale limit the listing shows Incomplete (a disconnected call is not In Progress)', shown.label === 'Continue Training' && shown.stage === 'Incomplete', JSON.stringify(shown));
        // Log in again in a fresh browser and resume.
        const b5 = await launch();
        try {
            q = await signInTo(b5);
            await startTraining(b5, q, btn(P));
            const resumedRow = row10();
            const words = sql("SELECT JSON_SEARCH(transcript_json, 'one', 'Can I get two egg rolls?') IS NOT NULL FROM ai_training_attempts WHERE public_id='" + pBefore.split('|')[1] + "'");
            const label = await q.evaluate(() => { const d = window.documentPictureInPicture.window.document; return (d.querySelector('.aot-pip__start') || {}).textContent || ''; });
            check('resuming closes the disconnected call (ENDED, reason disconnected), keeps its words, start time and attempt — and offers Call Again', /^(OPEN|AWAITING)\|ENDED\|disconnected\|3\|/.test(resumedRow) && resumedRow.endsWith('|' + startedAt) && words === '1' && /Call Again/.test(label) && sql("SELECT COUNT(*) FROM ai_training_attempts WHERE account_id=" + S + ' AND source_order_id=' + P + " AND status IN ('OPEN','AWAITING')") === '1', resumedRow + ' words=' + words + ' ' + label.trim());
            const c3 = await liveIn(q);
            const third = row10();
            check('Call Again: call number 4 on the same attempt, the first start time unchanged', c3 && /^(OPEN|AWAITING)\|IN_CALL\|.*\|4\|/.test(third) && third.endsWith('|' + startedAt), third);
            // A late call-done from the crashed call 2 arrives now: it may add words, never end call 3.
            await q.evaluate(async (u) => { const t = document.querySelector('input[name="_csrf"]').value; const f = new FormData(); f.append('call', '3'); f.append('seconds', '5'); f.append('reason', 'manual'); f.append('transcript', JSON.stringify([{ role: 'customer', text: 'Can I get two egg rolls?' }])); await fetch(u, { method: 'POST', body: f, headers: { 'X-CSRF-Token': t } }); }, '/ai-training/session/' + pBefore.split('|')[1] + '/call-done');
            const dup = sql("SELECT JSON_LENGTH(JSON_SEARCH(transcript_json, 'all', 'Can I get two egg rolls?')) FROM ai_training_attempts WHERE public_id='" + pBefore.split('|')[1] + "'");
            check('a late event from an older call does not end the live one, nor repeat its words', /^(OPEN|AWAITING)\|IN_CALL\|/.test(row10()) && (dup === '1' || dup === 'NULL' || dup === ''), row10() + ' dup=' + dup);
            await q.evaluate(() => window.__aotPanel.endCall());
            await wait(1500);
            check('ending call 3 records it (ENDED)', /^(OPEN|AWAITING)\|ENDED\|manual\|4\|/.test(row10()), row10());
        } finally {
            await b5.close();
        }
    }

    console.log('8. Ownership:');
    const anon = await (async () => { const o = await browser.createBrowserContext(); const q = await o.newPage(); await q.goto(BASE + '/login'); const r = await q.evaluate(async (u) => { const x = await fetch(u, { redirect: 'manual' }); return x.type === 'opaqueredirect' ? 'redirect' : x.status; }, '/ai-training/session/' + attempt + '/status'); await o.close(); return r; })();
    const unknown = await p.evaluate(async (u) => (await fetch(u)).status, '/ai-training/session/' + 'f'.repeat(32) + '/status');
    check('the status check needs a session (signed out → sign-in) and only answers for the owner\'s attempts (unknown id → 404)', anon === 'redirect' && unknown === 404, anon + ' / ' + unknown);
    check('no script errors on the listing', errors.length === 0, errors.join(' || '));

    await browser.close();
    console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
    process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
