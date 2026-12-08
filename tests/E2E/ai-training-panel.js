/*
 * AI Order Training — Start Training with the floating AI Customer panel, in HEADED Chrome (Document
 * Picture-in-Picture needs a real window). Nothing paid: the call's /connect request is answered in the
 * browser by a local FAKE voice peer (a second RTCPeerConnection with a tone and a data channel that sends
 * the voice engine's events), so the server never contacts OpenAI. Run the server with OPENAI_BASE_URL
 * pointing nowhere as a second safety net. Real voice: voice-latency.js, with the owner's approval only.
 * Synthetic fixture, test database.
 *
 *   KF_FIXTURES=$(DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-voice.php)
 *   server: DB_NAME=knowledge_forge_test ORDER_TESTING_DEMO_ORDERS_DIR=$KF_DEMO_DIR OPENAI_BASE_URL=http://127.0.0.1:9 php -S 127.0.0.1:8080 -t public public/index.php
 *   (cd tests/E2E && KF_FIXTURES=... KF_DEMO_DIR=... node ai-training-panel.js)
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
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
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: false, args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
    const p = (await browser.pages())[0] || await browser.newPage();
    // The fake voice peer: answers the panel's /connect offer, plays a tone on demand and sends engine events.
    const peer = await browser.newPage();
    await peer.evaluate(() => {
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
            pc.ondatachannel = (e) => { window.fake.dc = e.channel; };
            await pc.setRemoteDescription({ type: 'offer', sdp: offerSdp });
            await pc.setLocalDescription(await pc.createAnswer());
            await new Promise((r) => { if (pc.iceGatheringState === 'complete') { r(); return; } pc.addEventListener('icegatheringstatechange', () => { if (pc.iceGatheringState === 'complete') r(); }); setTimeout(r, 3000); });
            return pc.localDescription.sdp;
        };
        window.emit = (ev) => { const dc = window.fake && window.fake.dc; if (!dc || dc.readyState !== 'open') return false; dc.send(JSON.stringify(ev)); return true; };
        window.voice = (on) => { window.fake.gain.gain.value = on ? 0.6 : 0; };
    });
    let connects = 0;
    await p.setRequestInterception(true);
    p.on('request', async (req) => {
        if (req.method() === 'POST' && /\/session\/[0-9a-f]{32}\/connect$/.test(new URL(req.url()).pathname)) {
            connects++;
            const sdp = await peer.evaluate((o) => window.makeAnswer(o), req.postData() || '');
            req.respond({ status: 200, contentType: 'application/sdp', body: sdp });
            return;
        }
        req.continue();
    });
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

    console.log('1. Start Training opens the panel and the Practice Order — the listing stays:');
    const btn = (o) => 'form[action$="/' + o + '/train"] button';
    const tabs = await startTraining(browser, p, btn(O));
    const attempt = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    const text = await pip(p);
    check('one press: a compact floating AI Customer panel — orb, one status, Start Call and Finish Training only', !!text && /AI Customer/.test(text) && /Ready to call/.test(text) && /Start Call/.test(text) && /Finish Training/.test(text) && !/Order #|Delivery|Customer speaking|Listening to you|Volume|Not started|Cancel Training|Open Practice Order/.test(text), (text || '').replace(/\s+/g, ' ').slice(0, 140));
    const shape = await p.evaluate(() => { const w = window.documentPictureInPicture.window; const d = w.document; return { w: w.innerWidth, h: w.innerHeight, orb: !!d.querySelector('canvas.aot-pip__orb'), svg: d.querySelectorAll('button svg').length, emoji: [...d.querySelectorAll('button')].some((b) => /[\u{1F300}-\u{1FAFF}\u{2600}-\u{27BF}]/u.test(b.textContent)), menu: (d.querySelector('.aot-pip__menu') || {}).textContent || '' }; });
    check('about 320×360, an orb, SVG icons (no emoji) and the rest in the ⋯ menu (order, conversation, Practice Order, Cancel)', shape.w >= 300 && shape.w <= 360 && shape.h >= 290 && shape.h <= 420 && shape.orb && shape.svg >= 5 && !shape.emoji && /Order #8501/.test(shape.menu) && /Show conversation/.test(shape.menu) && /Open Practice Order/.test(shape.menu) && /Cancel Training/.test(shape.menu), JSON.stringify(Object.assign({}, shape, { menu: shape.menu.slice(0, 80) })));
    check('…the Practice Order opened in a new tab at the server-built Order58 address', tabs.some((u) => u === 'https://aot-voice-e2e.order58.com/admin/demo/order/make/8501-5165550142'), tabs.join(' | '));
    check('…and the listing stayed in its own tab', new URL(p.url()).pathname + new URL(p.url()).search === listing);
    check('the session exists once, with its Practice Order linked and the real customer (scenario v2)', !!attempt && sql("SELECT CONCAT_WS('|', status, practice_attempt_id IS NOT NULL, JSON_UNQUOTE(JSON_EXTRACT(scenario_json,'$.version')), JSON_UNQUOTE(JSON_EXTRACT(scenario_json,'$.name')), JSON_UNQUOTE(JSON_EXTRACT(scenario_json,'$.payment'))) FROM ai_training_attempts WHERE public_id='" + attempt + "'") === 'OPEN|1|2|Jamie Carter|credit card', attempt);
    await shot(p, 'panel-listing-behind');

    console.log('2. Duplicates are prevented:');
    await p.click(btn(P));
    await wait(800);
    check('a second Start Training while the panel is open is refused with a note (no second session)', (await p.evaluate(() => (document.querySelector('[data-aot-train-note]') || {}).textContent || '')).includes('already open') && sql("SELECT COUNT(*) FROM ai_training_attempts WHERE account_id=" + S + " AND status='OPEN'") === '1');
    const again = await p.evaluate(async (u) => { const f = document.querySelector('form[action$="/8501/train"]'); const r = await fetch(f.action, { method: 'POST', body: new FormData(f), headers: { Accept: 'application/json' } }); return (await r.json()).attemptId; });
    check('starting the same order again resumes the same session', again === attempt, again);

    console.log('2b. The call: controls and the single status follow the voice engine\'s events (local fake voice peer, no OpenAI):');
    const ui = (q) => p.evaluate((q) => { const d = window.documentPictureInPicture.window.document; const b = d.querySelector(q); return b ? { hidden: b.hidden || !!b.closest('[hidden]'), text: b.textContent.trim(), label: b.getAttribute('aria-label') || '', off: b.classList.contains('is-off') } : null; }, q);
    const press = (q) => p.evaluate((q) => { const b = window.documentPictureInPicture.window.document.querySelector(q); if (b) b.click(); return !!b; }, q);
    const panelStatus = () => p.evaluate(() => window.__aotPanel.status());
    const until = async (fn, ms) => { const end = Date.now() + (ms || 8000); let v; while (Date.now() < end) { v = await fn(); if (v) return v; await wait(200); } return v; };
    await pipClick(p, 'Start Call');
    const live = await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'));
    const s0 = await panelStatus();
    check('Start Call connects (one /connect, answered locally) and the status says Thinking… while the customer prepares to speak', !!live && connects === 1 && s0.text === 'Thinking…', connects + ' / ' + s0.text);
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
    await press('[aria-label="End call"]');
    await wait(1200);
    const ended = { s: await panelStatus(), again: await ui('.aot-pip__start'), timer: await ui('.aot-pip__timer'), mute: await ui('[aria-label="Mute microphone"]') };
    const saved = sql("SELECT CONCAT_WS('|', call_status, JSON_SEARCH(transcript_json, 'one', 'Hi, I would like to place an order for pickup.') IS NOT NULL) FROM ai_training_attempts WHERE public_id='" + attempt + "'");
    check('End Call → Call ended, the final duration and Call Again (the conversation is saved)', ended.s.text === 'Call ended' && /Call Again/.test(ended.again.text) && !ended.again.hidden && /^\d\d:\d\d$/.test(ended.timer.text) && !ended.timer.hidden && ended.mute.hidden && saved === 'ENDED|1', JSON.stringify(ended.s) + ' ' + ended.timer.text + ' ' + saved);
    await pipClick(p, 'Call Again');
    const live2 = await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'));
    check('Call Again connects once more — never two calls at once', !!live2 && connects === 2, String(connects));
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
    const fresh = demoFile(O, fx.demoId, 0);
    st = await status(p, attempt);
    check('the new file is reported by name', st.body.files.includes(fresh), JSON.stringify(st.body.files));
    await p.evaluate(() => window.__aotPanel.pollNow());
    for (let i = 0; i < 20 && (await p.evaluate(() => window.__aotPanel.training())) !== 'COMPLETED'; i++) await wait(500);
    const done = await pip(p);
    const row = sql("SELECT CONCAT_WS('|', status, score IS NOT NULL, demo_order_id IS NOT NULL, finished_at IS NOT NULL) FROM ai_training_attempts WHERE public_id='" + attempt + "'");
    check('the training completed automatically with the existing scoring', row === 'COMPLETED|1|1|1' && /Training completed/i.test(done || '') && /Your score: \d/.test(done || '') && /View Results/.test(done || ''), row + ' / ' + (done || '').replace(/\s+/g, ' ').slice(0, 200));
    const score = sql("SELECT score FROM ai_training_attempts WHERE public_id='" + attempt + "'");
    // The Score column exists on the agent/trainee listing only; there the panel fills it in place.
    const cell = await p.evaluate((o) => { const r = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); const c = r.querySelector('[data-aot-score]'); return c ? c.textContent.trim() : null; }, O);
    check('the staff listing behind the panel is unchanged (no Score column there); an agent listing would show ' + (+score) + '%', cell === null, String(cell));
    await p.evaluate(() => window.__aotPanel.pollNow());
    const fin = await p.evaluate(async (u) => { const f = document.querySelector('input[name="_csrf"]'); const r = await fetch(u, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': f.value } }); return r.json(); }, '/ai-training/session/' + attempt + '/finish');
    check('a later poll or a manual Finish never scores twice (same score, one demo order)', fin.status === 'COMPLETED' && String(fin.score) === String(+score) && sql('SELECT COUNT(*) FROM order_testing_demo_orders WHERE store_source_id=' + S + ' AND matched_attempt_id IS NOT NULL') === '1', JSON.stringify(fin));
    await shot(p, 'panel-completed-listing');
    const resultUrl = '/ai-training/attempt/' + attempt + '/result';
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), pipClick(p, 'View Results')]);
    check('View Results opens the result in the listing tab', new URL(p.url()).pathname === resultUrl && !!(await p.$('.ot-books')), new URL(p.url()).pathname);

    console.log('5. Manual Finish, ambiguity and Cancel on the pickup order:');
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await startTraining(browser, p, btn(P));
    const attempt2 = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    await pipClick(p, 'Finish Training');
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

    console.log('6. Closing the panel mid-training leaves a way back, and reopening creates nothing twice:');
    sql("DELETE FROM order_testing_attempts WHERE store_source_id=" + S + " AND initiated_by_id=987650001");
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await startTraining(browser, p, btn(P));
    const openRow = await p.evaluate(() => { const n = document.querySelector('[data-aot-train-note]'); return { text: n ? n.textContent : '', show: !!(n && n.querySelector('[data-aot-show]')) }; });
    check('while the panel is open the row says so and offers Show the panel', /panel is open/.test(openRow.text) && openRow.show, openRow.text);
    const closedAttempt = await p.evaluate(() => window.__aotPanel.attempt());
    const counts = () => sql("SELECT CONCAT_WS('|', (SELECT COUNT(*) FROM ai_training_attempts WHERE account_id=" + S + " AND status IN ('OPEN','AWAITING')), (SELECT COUNT(*) FROM order_testing_attempts WHERE store_source_id=" + S + " AND status='STARTED'))");
    const before6 = counts();
    await p.evaluate(() => window.documentPictureInPicture.window.close());
    await wait(800);
    const back = await p.evaluate(() => { const n = document.querySelector('[data-aot-train-note]'); const a = n && n.querySelector('a'); return { text: n ? n.textContent : '', href: a ? a.getAttribute('href') : '', reopen: !!(n && n.querySelector('[data-aot-reopen]')) }; });
    check('the listing says the panel was closed, offers Reopen and links to the training page (the fallback)', /panel was closed/.test(back.text) && back.reopen && /\/ai-training\/session\/[0-9a-f]{32}$/.test(back.href), JSON.stringify(back));
    // The floating panel is itself an about:blank page target; tabs are the other pages.
    const realTabs = () => browser.targets().filter((t) => t.type() === 'page' && t.url() !== 'about:blank').length;
    const tabsBefore = realTabs();
    await p.click('[data-aot-reopen]');
    await wait(2500);
    const reopened = await p.evaluate(() => ({ attempt: window.__aotPanel && window.__aotPanel.attempt(), text: window.documentPictureInPicture.window ? window.documentPictureInPicture.window.document.body.textContent : '' }));
    check('Reopen the panel brings back the SAME training (no new session, no new Practice Order, no new tab, no call)', reopened.attempt === closedAttempt && /Start Call/.test(reopened.text) && /Open Practice Order/.test(reopened.text) && counts() === before6 && realTabs() === tabsBefore, closedAttempt + ' / ' + before6 + ' → ' + counts() + ' / tabs ' + tabsBefore + ' → ' + realTabs() + ' / ' + (/Start Call/.test(reopened.text) && /Open Practice Order/.test(reopened.text)));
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
        const b2 = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: false, args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream',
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

    console.log('8. Ownership:');
    const anon = await (async () => { const o = await browser.createBrowserContext(); const q = await o.newPage(); await q.goto(BASE + '/login'); const r = await q.evaluate(async (u) => { const x = await fetch(u, { redirect: 'manual' }); return x.type === 'opaqueredirect' ? 'redirect' : x.status; }, '/ai-training/session/' + attempt + '/status'); await o.close(); return r; })();
    const unknown = await p.evaluate(async (u) => (await fetch(u)).status, '/ai-training/session/' + 'f'.repeat(32) + '/status');
    check('the status check needs a session (signed out → sign-in) and only answers for the owner\'s attempts (unknown id → 404)', anon === 'redirect' && unknown === 404, anon + ' / ' + unknown);
    check('no script errors on the listing', errors.length === 0, errors.join(' || '));

    await browser.close();
    console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
    process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
