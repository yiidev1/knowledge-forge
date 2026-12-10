/*
 * AI Order Training with Google Gemini Live as the AI customer's voice — the whole path, against a LOCAL Gemini
 * stand-in run by THIS script (no request reaches Google, nothing is paid):
 *
 *   Setting AI Tool (save Gemini) → Start Training → the server creates a locked single-use token at the stand-in
 *   (POST /v1beta/auth_tokens, the key in a header) → the panel opens the Live WebSocket with it → setup → the
 *   microphone streams 16 kHz PCM → "Hello?" prompt → turns, transcripts, the customer's audio, an interruption,
 *   a read-back checked by the server (check_read_back) → an early end_call REFUSED by the server (no Practice
 *   Order yet: the line stays open, one phone-system note) → the delivery address in parts with typing time between
 *   them (wait_for_typing, answered by the page) → the employee's goodbye answered by end_call, refused too (handled
 *   once, no tool response) → the trainee hangs up → call-done with the call's measurements → Call Again keeps the
 *   attempt's provider even after the setting changed → the order placed during the call → one spoken goodbye
 *   → the result shows the provider and model → Train Again uses the CURRENT setting → refusals and a dropped
 *   connection are explained. Every message is checked against the documented Live API shapes.
 *
 * Runs in Chrome's new headless mode (it supports the floating panel); KF_HEADED=1 shows the window.
 *
 *   KF_FIXTURES=$(DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-voice.php)
 *   server: DB_NAME=knowledge_forge_test ORDER_TESTING_DEMO_ORDERS_DIR=$KF_DEMO_DIR OPENAI_API_KEY=sk-local-test \
 *     AI_TRAINING_REALTIME_BASE_URL=http://127.0.0.1:9/v1 GEMINI_API_KEY=e2e-gemini-key \
 *     GEMINI_API_BASE_URL=http://127.0.0.1:8097 GEMINI_WEBSOCKET_URL=ws://127.0.0.1:8097 php -S 127.0.0.1:8080 -t public public/index.php
 *   (cd tests/E2E && KF_FIXTURES=... KF_DEMO_DIR=... node ai-training-gemini.js)
 */
const fs = require('fs');
const path = require('path');
const http = require('http');
const { execFileSync } = require('child_process');
const { WebSocketServer } = require('ws');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const DEMO_DIR = process.env.KF_DEMO_DIR;
const DB = process.env.KF_TEST_DB || 'knowledge_forge_test';
const KEY = 'e2e-gemini-key';
const WS_PATH = '/ws/google.ai.generativelanguage.v1beta.GenerativeService.BidiGenerateContentConstrained';
const S = fx.store;
const O = fx.order;
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + String(detail).slice(0, 260) + ']')); if (!ok) failures++; };
const until = async (fn, ms) => { const end = Date.now() + (ms || 8000); let v; while (Date.now() < end) { v = await fn(); if (v) return v; await wait(100); } return v; };

/* ---- the Gemini Live stand-in ------------------------------------------------------------------ */

const gemini = { tokens: [], issued: {}, used: {}, socket: null, received: [], setup: null, refuse: 0, closes: [] };
const tone = (seconds) => {
    const n = Math.round(24000 * seconds);
    const b = Buffer.alloc(n * 2);
    for (let i = 0; i < n; i++) b.writeInt16LE(Math.round(Math.sin(i * 2 * Math.PI * 440 / 24000) * 9000), i * 2);
    return b.toString('base64');
};
const say = (text, seconds, extra) => {
    const ws = gemini.socket;
    ws.send(JSON.stringify({ serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: tone(seconds || 0.6) } }] } } }));
    ws.send(JSON.stringify({ serverContent: { outputTranscription: { text } } }));
    if (extra) extra(ws);
    ws.send(JSON.stringify({ serverContent: { turnComplete: true }, usageMetadata: { promptTokenCount: 1500, responseTokenCount: 120, totalTokenCount: 1620, promptTokensDetails: [{ modality: 'AUDIO', tokenCount: 300 }, { modality: 'TEXT', tokenCount: 1200 }], responseTokensDetails: [{ modality: 'AUDIO', tokenCount: 120 }] } }));
};
const employee = (text) => {
    const ws = gemini.socket;
    ws.send(JSON.stringify({ voiceActivity: { type: 'ACTIVITY_START' } }));
    ws.send(JSON.stringify({ serverContent: { inputTranscription: { text } } }));
    ws.send(JSON.stringify({ voiceActivity: { type: 'ACTIVITY_END' } }));
};
const sent = (filter) => gemini.received.filter(filter);
const usage = { promptTokenCount: 1500, responseTokenCount: 120, totalTokenCount: 1620, promptTokensDetails: [{ modality: 'AUDIO', tokenCount: 300 }, { modality: 'TEXT', tokenCount: 1200 }], responseTokensDetails: [{ modality: 'AUDIO', tokenCount: 120 }] };
// One part of the address, the way a BLOCKING call comes mid-turn: audio, the call, its late transcription — and no
// turnComplete (the model waits for the answer).
const addressPart = (text, seconds, callId) => {
    const ws = gemini.socket;
    ws.send(JSON.stringify({ serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: tone(seconds) } }] } } }));
    ws.send(JSON.stringify({ toolCall: { functionCalls: [{ id: callId, name: 'wait_for_typing', args: {} }] } }));
    ws.send(JSON.stringify({ serverContent: { outputTranscription: { text } } }));
};
const notes = (re) => sent((m) => m.clientContent && re.test(m.clientContent.turns[0].parts[0].text));

const rest = http.createServer((req, res) => {
    let body = '';
    req.on('data', (d) => { body += d; });
    req.on('end', () => {
        if (req.method === 'POST' && req.url === '/v1beta/auth_tokens') {
            const parsed = JSON.parse(body || '{}');
            gemini.tokens.push({ key: req.headers['x-goog-api-key'], body: parsed, raw: body });
            if (req.headers['x-goog-api-key'] !== KEY) { res.writeHead(403, { 'Content-Type': 'application/json' }); res.end('{"error":{"code":403,"status":"PERMISSION_DENIED"}}'); return; }
            if (gemini.refuse) { const code = gemini.refuse; gemini.refuse = 0; res.writeHead(code, { 'Content-Type': 'application/json' }); res.end('{"error":{"code":' + code + ',"status":"NOT_FOUND"}}'); return; }
            const name = 'auth_tokens/e2e-' + gemini.tokens.length;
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
        gemini.socket = ws;
        let first = true;
        ws.on('message', (data) => {
            const m = JSON.parse(String(data));
            gemini.received.push(m);
            if (first) { first = false; gemini.setup = m; ws.send(JSON.stringify({ setupComplete: {} })); }
        });
        ws.on('close', (code) => { gemini.closes.push(code); });
    });
});

/* ---- the page ------------------------------------------------------------------------------------ */

const pipText = (p) => p.evaluate(() => { const w = window.documentPictureInPicture && window.documentPictureInPicture.window; return w ? w.document.body.innerText : ''; });
const panelState = (p) => p.evaluate(() => window.__aotPanel ? window.__aotPanel.status().text : '');
const pipClick = (p, text) => p.evaluate((t) => { const w = window.documentPictureInPicture.window; const b = [...w.document.querySelectorAll('button')].find((x) => x.textContent.includes(t)); if (b) { b.click(); } return !!b; }, text);
const transcript = (p) => p.evaluate(() => { const w = window.documentPictureInPicture.window; return [...w.document.querySelectorAll('.aot-msg')].map((li) => li.textContent.replace(/\s+/g, ' ').trim()); });
const row = (publicId) => sql("SELECT CONCAT_WS('|', status, call_status, IFNULL(call_end_reason,'-'), ai_provider, IFNULL(ai_model,'-'), IFNULL(ai_voice,'-')) FROM ai_training_attempts WHERE public_id='" + publicId + "'");
const demoFile = (order, demoId) => {
    const now = Math.floor(Date.now() / 1000);
    const demo = Object.assign({}, fx.demoTemplate, { id: demoId, is_test: 1, created_at: now, updated_at: now });
    demo.items = (fx.demoTemplate.items || []).map((i) => Object.assign({}, i, { order_id: demoId }));
    fs.writeFileSync(path.join(DEMO_DIR, order + '-' + demoId + '.json'), JSON.stringify(demo));
};
const closeOrder58Tabs = async (browser, keep) => {
    for (const t of browser.targets()) {
        if (t.type() === 'page' && /order58\.com/.test(t.url())) { const tp = await t.page(); if (tp && tp !== keep) await tp.close(); }
    }
};

(async () => {
    await new Promise((r) => rest.listen(8097, '127.0.0.1', r));
    fs.rmSync(DEMO_DIR, { recursive: true, force: true });
    fs.mkdirSync(DEMO_DIR, { recursive: true });
    const browser = await puppeteer.launch({
        executablePath: '/usr/bin/google-chrome',
        headless: process.env.KF_HEADED === '1' ? false : 'new',
        args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--autoplay-policy=no-user-gesture-required', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.googleapis.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'],
    });
    const p = (await browser.pages())[0] || await browser.newPage();
    await p.setViewport({ width: 1480, height: 900 });
    const errors = [];
    p.on('pageerror', (e) => errors.push(e.message));
    const connectBodies = [];
    p.on('response', async (r) => { if (/\/session\/[0-9a-f]{32}\/connect$/.test(r.url())) { connectBodies.push(await r.text().catch(() => '')); } });

    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', fx.admin);
    await p.type('input[name="password"]', fx.adminPassword);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    const listing = '/ai-training?store=' + S;
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    const adminId = sql("SELECT id FROM admin_users WHERE username='" + fx.admin + "'");
    sql("DELETE FROM ai_training_preferences WHERE actor_type='ADMIN' AND actor_id=" + adminId);

    console.log('1. Setting AI Tool: the modal opens on the saved choice (OpenAI by default); Google Gemini is saved:');
    const csp = await p.evaluate(async (u) => (await fetch(u)).headers.get('content-security-policy'), listing);
    check('the listing allows the Gemini WebSocket (configured base) in its content-security policy — and nothing else new', /connect-src 'self' ws:\/\/127\.0\.0\.1:8097;/.test(csp || ''), csp);
    await p.click('[data-aot-provider-open]');
    await wait(400);
    const dialog = await p.evaluate(() => { const d = document.getElementById('aot-provider-dialog'); const s = document.getElementById('aot-provider-select'); return { open: d.open, title: d.querySelector('h2').textContent.trim(), value: s.value, model: d.querySelector('[data-aot-provider-model]').textContent.trim(), gemini: s.querySelector('option[value="gemini"]').textContent.trim(), save: d.querySelector('[data-aot-provider-save]').disabled }; });
    check('AI Tool Settings opens with OpenAI selected and its configured model shown', dialog.open && dialog.title === 'AI Tool Settings' && dialog.value === 'openai' && /gpt-realtime/.test(dialog.model) && dialog.gemini === 'Google Gemini' && !dialog.save, JSON.stringify(dialog));
    await p.select('#aot-provider-select', 'gemini');
    const shown = await p.evaluate(() => document.querySelector('[data-aot-provider-model]').textContent.trim());
    check('choosing Google Gemini shows its configured model (read-only)', shown === 'gemini-4-live', shown);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-aot-provider-save]')]);
    const after = await p.evaluate(() => ({ text: document.body.innerText, line: (document.querySelector('[data-aot-provider-current]') || {}).textContent || '' }));
    check('saved: a success message, the page names Google Gemini, and the choice is stored for this person', /AI provider saved: Google Gemini \(gemini-4-live\)/.test(after.text) && /Google Gemini/.test(after.line) && sql("SELECT ai_provider FROM ai_training_preferences WHERE actor_type='ADMIN' AND actor_id=" + adminId) === 'gemini', after.line.replace(/\s+/g, ' '));
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    check('after a reload the modal still opens on Google Gemini', (await p.evaluate(() => document.getElementById('aot-provider-select').value)) === 'gemini');

    console.log('2. Start Training: a locked, single-use token — the key and the order stay on the server:');
    await p.click('form[action$="/' + O + '/train"] button');
    await wait(1500);
    if (!(await p.evaluate(() => !!window.__aotPanel))) { await p.click('form[action$="/' + O + '/train"] button'); await wait(1500); }
    {
        // The Practice Order opens in a compact popup WINDOW of its own (not a tab beside this listing).
        const practice = await until(() => browser.targets().find((t) => t.type() === 'page' && /order58\.com/.test(t.url())), 8000);
        const cdp = await browser.target().createCDPSession();
        const idOf = (t) => t._targetId || (t._getTargetInfo && t._getTargetInfo().targetId);
        const listWin = await cdp.send('Browser.getWindowForTarget', { targetId: idOf(p.target()) });
        const popWin = practice ? await cdp.send('Browser.getWindowForTarget', { targetId: idOf(practice) }) : null;
        check('the Practice Order opened in its own compact, separate window (a popup, not a tab of this one)', !!popWin && popWin.windowId !== listWin.windowId && popWin.bounds.width >= 700 && popWin.bounds.width <= 1300 && popWin.bounds.height >= 500, JSON.stringify({ list: listWin.bounds, popup: popWin && popWin.bounds }));
        await cdp.detach();
    }
    await closeOrder58Tabs(browser, p);
    await p.bringToFront();
    const attempt = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    const live = await until(() => p.evaluate(() => window.__aotPanel && window.__aotPanel.state() === 'live'), 10000);
    const token = gemini.tokens[0] || { body: {} };
    const setup = token.body.bidiGenerateContentSetup || {};
    const instructions = (((setup.systemInstruction || {}).parts || [])[0] || {}).text || '';
    check('the call connected by itself over the Gemini WebSocket', !!live && gemini.tokens.length === 1 && !!gemini.socket, gemini.tokens.length);
    check('the token request carried the key in its header only, single use, one minute to start, the setup locked', token.key === KEY && !token.raw.includes(KEY) && token.body.uses === 1 && !!token.body.newSessionExpireTime && !!token.body.expireTime && !('fieldMask' in token.body), JSON.stringify({ uses: token.body.uses, n: token.body.newSessionExpireTime }));
    const decl = setup.tools[0].functionDeclarations;
    check('the locked setup: gemini-4-live, the configured voice, audio out, both transcriptions, end_call (non-blocking), check_read_back and wait_for_typing (blocking)', setup.model === 'models/gemini-4-live' && setup.generationConfig.responseModalities[0] === 'AUDIO' && !!setup.generationConfig.speechConfig.voiceConfig.prebuiltVoiceConfig.voiceName && !!setup.inputAudioTranscription && !!setup.outputAudioTranscription && decl.length === 3 && decl[0].name === 'end_call' && decl[0].behavior === 'NON_BLOCKING' && decl[1].name === 'check_read_back' && decl[1].behavior === 'BLOCKING' && decl[2].name === 'wait_for_typing' && decl[2].behavior === 'BLOCKING', setup.model);
    check('the customer is the shared one: the original order\'s items and the disclosure rules, plus the phone-system note', /Boneless Spare Ribs/.test(instructions) && /FIVE PRIVATE DETAILS/.test(instructions) && /\[Phone system:/.test(instructions), instructions.length + ' chars');
    const connectBody = connectBodies[0] || '';
    check('the browser received only the WebSocket address and names — no key, no order, no customer', /access_token=auth_tokens%2Fe2e-1/.test(connectBody) && !connectBody.includes(KEY) && !/Spare Ribs|Jamie|Riley|FIVE PRIVATE/.test(connectBody), connectBody.slice(0, 160));
    check('the attempt records Google Gemini, its model and voice; the call started', /^OPEN\|IN_CALL\|-\|gemini\|gemini-4-live\|.+$/.test(row(attempt)), row(attempt));
    check('the panel\'s first message is a setup naming the model (the token decides the rest)', !!gemini.setup && gemini.setup.setup && gemini.setup.setup.model === 'models/gemini-4-live', JSON.stringify(gemini.setup));

    console.log('3. The microphone streams 16 kHz PCM; the customer says "Hello?" when the employee stays silent:');
    await until(() => sent((m) => m.realtimeInput && m.realtimeInput.audio).length >= 20, 6000);
    const audio = sent((m) => m.realtimeInput && m.realtimeInput.audio);
    const chunk = audio.length ? Buffer.from(audio[0].realtimeInput.audio.data, 'base64') : Buffer.alloc(0);
    check('realtime audio input: mono 16-bit PCM, "audio/pcm;rate=16000", 40 ms chunks', audio.length >= 20 && audio[0].realtimeInput.audio.mimeType === 'audio/pcm;rate=16000' && chunk.length === 1280, audio.length + ' chunks, ' + chunk.length + ' bytes, ' + (audio[0] ? audio[0].realtimeInput.audio.mimeType : '-'));
    const hello = await until(() => sent((m) => m.clientContent).find((m) => /^\[Phone system: The employee picked up the phone/.test(m.clientContent.turns[0].parts[0].text)), 9000);
    check('after 6 s of silence the "Hello?" prompt goes as ONE phone-system note (a user turn, turnComplete)', !!hello && hello.clientContent.turnComplete === true && hello.clientContent.turns[0].role === 'user' && sent((m) => m.clientContent).length === 1);
    say('Hello?', 0.5);
    const spoke = await until(async () => (await p.evaluate(() => window.__aotPanel.aiLevel())) > 0.01, 3000);
    check('the customer\'s 24 kHz audio plays (the panel\'s meter hears it)', !!spoke);
    await wait(900);

    console.log('4. Turns, transcripts and an interruption, as the panel already handles them for OpenAI:');
    gemini.socket.send(JSON.stringify({ voiceActivity: { type: 'ACTIVITY_START' } }));
    const listening = await until(async () => (await panelState(p)) === 'Listening…', 2000);
    gemini.socket.send(JSON.stringify({ serverContent: { inputTranscription: { text: 'Thank you for calling, ' } } }));
    gemini.socket.send(JSON.stringify({ serverContent: { inputTranscription: { text: 'what can I get you?' } } }));
    gemini.socket.send(JSON.stringify({ voiceActivity: { type: 'ACTIVITY_END' } }));
    const thinking = await until(async () => (await panelState(p)) === 'Thinking…', 2000);
    check('the employee speaking → Listening…, done → Thinking…', !!listening && !!thinking);
    say('Can I get the boneless spare ribs?', 0.6);
    await wait(1200);
    await p.evaluate(() => { const w = window.documentPictureInPicture.window; [...w.document.querySelectorAll('button')].find((x) => /Show conversation/.test(x.textContent)).click(); });
    const lines = await transcript(p);
    check('the conversation shows both sides in order, with the employee\'s words joined', lines.some((l) => /You\s*Thank you for calling, what can I get you\?/.test(l)) && lines.some((l) => /Customer\s*Can I get the boneless spare ribs\?/.test(l)) && lines.findIndex((l) => /Thank you for calling/.test(l)) < lines.findIndex((l) => /spare ribs/.test(l)), JSON.stringify(lines));
    // A long answer the employee cuts into.
    gemini.socket.send(JSON.stringify({ serverContent: { modelTurn: { parts: [{ inlineData: { mimeType: 'audio/pcm;rate=24000', data: tone(3) } }] } } }));
    await until(async () => (await p.evaluate(() => window.__aotPanel.aiLevel())) > 0.01, 2000);
    gemini.socket.send(JSON.stringify({ voiceActivity: { type: 'ACTIVITY_START' } }));
    gemini.socket.send(JSON.stringify({ serverContent: { interrupted: true } }));
    const cut = await until(async () => (await p.evaluate(() => window.__aotPanel.aiLevel())) < 0.002, 1500);
    gemini.socket.send(JSON.stringify({ serverContent: { turnComplete: true } }));
    gemini.socket.send(JSON.stringify({ serverContent: { inputTranscription: { text: 'Sorry, large or small?' } } }));
    gemini.socket.send(JSON.stringify({ voiceActivity: { type: 'ACTIVITY_END' } }));
    check('interrupted: the customer\'s queued audio stops at once', !!cut);
    say('Large, please.', 0.4);
    await wait(900);

    console.log('4b. A wrong read-back: the customer asks the server to compare it (check_read_back) and gets the corrections:');
    employee('So that\'s two Boneless Spare Ribs with shrimp fried rice and extra BBQ sauce, and two Apple Snapple. Right?');
    const readBack = { functionCalls: [{ id: 'rb-1', name: 'check_read_back', args: { whole_order: true, items: [
        { name: 'Boneless Spare Ribs', quantity: 2, details: ['shrimp fried rice', 'extra BBQ sauce'] },
        { name: 'Apple Snapple', quantity: 2, details: [] },
    ] } }] };
    gemini.socket.send(JSON.stringify({ toolCall: readBack }));
    const rbAnswer = await until(() => sent((m) => m.toolResponse && m.toolResponse.functionResponses[0].id === 'rb-1')[0], 5000);
    const rb = rbAnswer ? rbAnswer.toolResponse.functionResponses[0] : {};
    const rbResult = (rb.response || {}).result || {};
    const rbText = JSON.stringify(rbResult.corrections || []);
    check('the read-back is answered once, by name, with the server\'s comparison — and no SILENT scheduling (the customer answers with it)', !!rbAnswer && rb.name === 'check_read_back' && rbResult.matches === false && !('scheduling' in (rb.response || {})), JSON.stringify(rb).slice(0, 200));
    check('the comparison names the wrong quantity AND both things left out (food only, nothing private)', /you want 1, not 2/.test(rbText) && /Add egg/.test(rbText) && /Well done/.test(rbText) && !/Jamie|5165550142|Test Avenue|card/i.test(JSON.stringify(rbResult)), rbText);
    say('Actually, just one, with egg, well done.', 0.5);
    await wait(900);

    console.log('4c. An end_call right after the read-back (the employee has not wrapped up) gets ONE check: the line stays open, one phone-system note:');
    say('Yes, that\'s right. Thanks, bye!', 0.5, (ws) => { ws.send(JSON.stringify({ toolCall: { functionCalls: [{ id: 'fc-0', name: 'end_call', args: { reason: 'order_complete' } }] } })); });
    await wait(4000);
    check('the early end_call did not hang up (the employee can still say the order is in)', (await p.evaluate(() => window.__aotPanel.state())) === 'live' && !sent((m) => m.toolResponse && m.toolResponse.functionResponses[0].name === 'end_call').length, await panelState(p));
    const refused = notes(/^\[Phone system: Not hung up yet — check first/);
    check('…the server asks the customer to check (no wrap-up by the employee yet) ONCE, as a phone-system note in Gemini\'s own words', refused.length === 1 && refused[0].clientContent.turnComplete === true && /haven't placed my order yet/.test(refused[0].clientContent.turns[0].parts[0].text), JSON.stringify(refused.map((m) => m.clientContent.turns[0].parts[0].text.slice(0, 90))));
    say('Oh, sorry — one more thing, it\'s for delivery.', 0.5);
    await wait(900);

    console.log('4d. The delivery address in parts: after each part the customer gives the employee time to type (wait_for_typing):');
    employee('Sure. What is the delivery address?');
    await wait(300);
    const typedFrom = Date.now();
    addressPart('Sure, it\'s 61 Test Avenue.', 0.8, 'wt-1');
    const wt1 = await until(() => sent((m) => m.toolResponse && m.toolResponse.functionResponses[0].id === 'wt-1')[0], 9000);
    const waitedMs = Date.now() - typedFrom;
    const wt1r = wt1 ? wt1.toolResponse.functionResponses[0] : {};
    check('the part is heard, then about 3 s of typing time — answered once by the page, "go on", never SILENT (the customer continues)', !!wt1 && waitedMs >= 3500 && waitedMs <= 6000 && wt1r.name === 'wait_for_typing' && wt1r.response.result.go_on === true && !('scheduling' in wt1r.response), waitedMs + ' ms ' + JSON.stringify(wt1r).slice(0, 160));
    const addrLines = await transcript(p);
    check('the part\'s late transcript joins its own reply — one customer line, no extra reply opened', addrLines.filter((l) => /61 Test Avenue/.test(l)).length === 1 && (await panelState(p)) !== 'Speaking…', JSON.stringify(addrLines.slice(-3)));
    // The customer goes on by itself with the next part — the employee never said "okay" or "one moment".
    addressPart('Apartment 2.', 0.5, 'wt-2');
    await wait(1600);
    const beforeWords = sent((m) => m.toolResponse && m.toolResponse.functionResponses[0].id === 'wt-2').length;
    employee('Sorry, which apartment?');
    const wt2 = await until(() => sent((m) => m.toolResponse && m.toolResponse.functionResponses[0].id === 'wt-2')[0], 1500);
    check('the employee speaks during the typing time: the wait ends at once ("do not go on") and they are answered instead', beforeWords === 0 && !!wt2 && wt2.toolResponse.functionResponses[0].response.result.go_on === false, JSON.stringify(wt2 ? wt2.toolResponse.functionResponses[0].response.result : null));
    gemini.socket.send(JSON.stringify({ serverContent: { turnComplete: true }, usageMetadata: usage }));
    say('Apartment two. Then Freeport, one one five two zero.', 0.6);
    await wait(900);

    console.log('5. The employee says goodbye before the whole order was said (end_call) — one check: the line stays open; the trainee hangs up; the call recorded:');
    employee('Okay, that\'s all set. Bye!');
    const goodbyeCall = { functionCalls: [{ id: 'fc-1', name: 'end_call', args: { reason: 'employee_asked' } }] };
    say('Thanks, bye!', 0.5, (ws) => { ws.send(JSON.stringify({ toolCall: goodbyeCall })); ws.send(JSON.stringify({ toolCall: goodbyeCall })); });
    await wait(3000);
    const responses = sent((m) => m.toolResponse && m.toolResponse.functionResponses[0].name === 'end_call');
    const stillLive = (await p.evaluate(() => window.__aotPanel.state())) === 'live';
    check('an AI hang-up after the employee\'s goodbye, with an item never said, gets a check: the call stays open', stillLive, await panelState(p));
    // end_call gets no tool response (on a live call one made Gemini start speaking again); one note per employee turn.
    check('the repeated end_call is handled once — ONE more note (the employee spoke since the last), no tool response', responses.length === 0 && notes(/^\[Phone system: Not hung up yet — check first/).length === 2, JSON.stringify(responses.map((r) => r.toolResponse)) + ' notes=' + notes(/^\[Phone system: Not hung up yet — check first/).length);
    await p.evaluate(() => window.__aotPanel.endCall());
    const ended = await until(() => p.evaluate(() => window.__aotPanel.state() === 'ended'), 8000);
    check('the trainee\'s own Hang up still ends the call at once', !!ended, await panelState(p));
    await until(() => gemini.closes.length >= 1, 3000);
    check('the WebSocket was closed normally (1000)', gemini.closes[0] === 1000, gemini.closes.join(','));
    await wait(1500);
    const saved = JSON.parse(sql("SELECT state_json FROM ai_training_attempts WHERE public_id='" + attempt + "'") || '{}');
    const m1 = (saved.metrics || {})['1'] || {};
    check('call-done saved the call: ended by the trainee (manual) — not completed — the conversation kept', /^OPEN\|ENDED\|manual\|gemini\|/.test(row(attempt)) && /what can I get you/.test(sql("SELECT transcript_json FROM ai_training_attempts WHERE public_id='" + attempt + "'")), row(attempt));
    check('the call\'s measurements were stored with the provider and model from the SERVER', m1.provider === 'gemini' && m1.model === 'gemini-4-live' && typeof m1.connectMs === 'number' && m1.turns >= 3 && m1.interruptions >= 1 && m1.toolCalls === 5 && m1.agentLines >= 3 && m1.customerLines >= 3 && m1.usage && m1.usage.reports >= 4 && m1.usage.totalTokens === 1620 * m1.usage.reports && m1.usageScope === 'sum_of_turn_reports', JSON.stringify(m1).slice(0, 260));

    console.log('6. Call Again keeps the attempt\'s provider even after the setting changed:');
    sql("UPDATE ai_training_preferences SET ai_provider='openai' WHERE actor_type='ADMIN' AND actor_id=" + adminId);
    await pipClick(p, 'Call Again');
    const live2 = await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'), 8000);
    check('Call Again opened a second Gemini session with a new token, same model', !!live2 && gemini.tokens.length === 2 && gemini.tokens[1].body.bidiGenerateContentSetup.model === 'models/gemini-4-live' && /\|gemini\|gemini-4-live\|/.test(row(attempt)), gemini.tokens.length);

    console.log('7. The order is placed during the conversation: one spoken goodbye, then the line closes:');
    demoFile(O, fx.demoId);
    await p.evaluate(() => window.__aotPanel.pollNow());
    const asked = await until(() => sent((m) => m.clientContent).find((m) => /^\[Phone system: The employee has just placed your order/.test(m.clientContent.turns[0].parts[0].text)), 8000);
    check('the goodbye is asked as ONE phone-system note', !!asked && sent((m) => m.clientContent && /placed your order/.test(m.clientContent.turns[0].parts[0].text)).length === 1);
    say('Thank you, have a nice day!', 0.6);
    const done = await until(async () => /Training completed/i.test(await pipText(p)), 10000);
    // The call-done request (keepalive) lands a moment after the panel shows the result.
    await until(() => /^COMPLETED\|ENDED\|/.test(row(attempt)), 5000);
    check('the training completed, scored once, the line closed after the goodbye', !!done && /^COMPLETED\|ENDED\|order_submitted\|gemini\|gemini-4-live\|/.test(row(attempt)), row(attempt));
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0', timeout: 15000 }).catch(() => null), p.bringToFront()]);
    await p.goto(BASE + '/ai-training/attempt/' + attempt + '/result', { waitUntil: 'networkidle0' });
    const result = await p.evaluate(() => [...document.querySelectorAll('[data-aot-result-provider]')].map((e) => e.textContent.replace(/\s+/g, ' ').trim()));
    check('the result names the AI provider and model', result.some((t) => /AI provider: Google Gemini · AI model: gemini-4-live/.test(t)), JSON.stringify(result));
    await p.goto(BASE + '/ai-training/order/original/' + S + '/' + O + '/results', { waitUntil: 'networkidle0' });
    const listCell = await p.evaluate(() => (document.querySelector('td[data-aot-provider="gemini"]') || {}).textContent || '');
    await p.goto(BASE + '/ai-training/order/original/' + S + '/' + O + '/results?provider=openai', { waitUntil: 'networkidle0' });
    const filtered = await p.evaluate(() => document.querySelectorAll('td[data-aot-provider]').length);
    check('the attempts list shows the provider and model, and the provider filter hides the other provider', /Google Gemini/.test(listCell) && /gemini-4-live/.test(listCell) && filtered === 0, listCell.replace(/\s+/g, ' ') + ' / ' + filtered);

    console.log('8. Train Again uses the CURRENT setting (OpenAI now) — a new attempt, the old one untouched:');
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    await p.click('form[action$="/' + O + '/train"] button');
    await wait(2500);
    await closeOrder58Tabs(browser, p);
    await p.bringToFront();
    const second = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    check('the new attempt records OpenAI; the Gemini attempt keeps Gemini', !!second && second !== attempt && /\|openai\|gpt-realtime/.test(row(second)) && /\|gemini\|/.test(row(attempt)), row(second));
    await p.evaluate(() => window.__aotPanel && window.__aotPanel.endCall());
    await wait(500);
    sql("UPDATE ai_training_attempts SET status='CANCELLED' WHERE public_id='" + second + "'");

    console.log('9. Refusals and a dropped connection are explained — never another provider instead:');
    sql("UPDATE ai_training_preferences SET ai_provider='gemini' WHERE actor_type='ADMIN' AND actor_id=" + adminId);
    await p.goto(BASE + listing, { waitUntil: 'networkidle0' });
    gemini.refuse = 404;
    await p.click('form[action$="/' + fx.pickupOrder + '/train"] button');
    await wait(3000);
    await closeOrder58Tabs(browser, p);
    await p.bringToFront();
    const refusedText = await until(async () => { const t = await pipText(p); return /does not offer this model/.test(t) ? t : ''; }, 6000);
    const third = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    check('a model the key may not use: the panel says so, Connect call is offered, and the attempt stays Gemini (not started)', !!refusedText && /^OPEN\|NOT_STARTED\|-\|gemini\|/.test(row(third)), row(third));
    await pipClick(p, 'Connect call');
    const live3 = await until(() => p.evaluate(() => window.__aotPanel.state() === 'live'), 8000);
    gemini.socket.close(1011, 'internal error');
    const dropped = await until(async () => /The call dropped: internal error/.test(await pipText(p)), 5000);
    await wait(1200);
    check('the connection drops mid-call: "The call dropped", Call Again offered, the call recorded as lost', !!live3 && !!dropped && /Call Again/.test(await pipText(p)) && /\|ENDED\|lost\|gemini\|/.test(row(third)), row(third));
    await p.evaluate(() => { const w = window.documentPictureInPicture.window; if (w) w.close(); });

    check('no script errors on the page', errors.length === 0, errors.join(' | '));
    sql("DELETE FROM ai_training_preferences WHERE actor_type='ADMIN' AND actor_id=" + adminId);
    await browser.close();
    rest.close();
    console.log(failures === 0 ? 'ALL PASS' : failures + ' FAILURE(S)');
    process.exit(failures === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(2); });
