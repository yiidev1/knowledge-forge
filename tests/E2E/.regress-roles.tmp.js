/*
 * The floating AI Customer panel for every reader of AI Order Training, in real (headed) Chrome: an agent,
 * a trainee, an operation user (all signed in through the real /login form against the local Order58
 * stand-in) and an administrator using "Login as User" on a trainee and on an agent. No voice call and no
 * OpenAI request: Start Training connects the call by itself, so the SERVER must be pointed at an address that
 * does not answer (AI_TRAINING_REALTIME_BASE_URL=http://127.0.0.1:9/v1, OPENAI_API_KEY=sk-local-test) — the
 * connection then fails at once and the panel offers Connect call. No request reaches the real Order58
 * (*.order58.com does not resolve; the stand-in answers sign-in). Test database and synthetic fixture only.
 *
 * Per reader: Start Training opens the panel and the Practice Order tab and the listing stays; the session is
 * attributed to that reader (and stamped with the impersonation session while impersonating); the panel's
 * light check answers on the reader's own mount; Cancel ends it. The trainee also completes once through a
 * new demo-order file, and the agent-mount Score cell updates behind the panel without a reload.
 *
 * Same environment as tests/E2E/ai-training-trainee.js (seed-ai-training-trainee.php + mock-order58-auth.php
 * on :8099 + the app on :8080 with the ORDER58_* overrides AND the two voice overrides above), then:
 *   (cd tests/E2E && KF_FIXTURES=... KF_MOCK_USERS=... KF_DEMO_DIR=... node ai-training-panel-roles.js)
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const USERS_FILE = process.env.KF_MOCK_USERS;
const DEMO_DIR = process.env.KF_DEMO_DIR;
const DB = process.env.KF_TEST_DB || 'knowledge_forge_test';
const PW = fx.mock.password;
const U = fx.mock.users;
const S = fx.store;
const O = fx.order;
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + detail + ']')); if (!ok) failures++; };
const pathOf = (p) => new URL(p.url()).pathname;
const pip = (p) => p.evaluate(() => { const w = window.documentPictureInPicture && window.documentPictureInPicture.window; return w ? w.document.body.innerText : null; });
const pipClick = (p, t) => p.evaluate((t) => { const w = window.documentPictureInPicture.window; const b = [...w.document.querySelectorAll('button')].find((x) => x.textContent.includes(t) && !x.hidden); if (b) { b.click(); return true; } return false; }, t);
const row = (attempt) => sql("SELECT CONCAT_WS('|', status, actor_type, actor_id, IFNULL(impersonation_session_id, '-'), practice_attempt_id IS NOT NULL) FROM ai_training_attempts WHERE public_id='" + attempt + "'");

// One tab in the default browser context (Picture-in-Picture is per window; a fresh incognito context hung the
// protocol), with the cookies cleared between readers so every reader has their own session.
let main = null;
async function signIn(browser, username, password = PW) {
    if (!main) {
        main = (await browser.pages())[0] || await browser.newPage();
        await main.setViewport({ width: 1480, height: 900 });
    }
    const p = main;
    const cdp = await p.target().createCDPSession();
    await cdp.send('Network.clearBrowserCookies');
    await cdp.detach();
    const ctx = { close: async () => {} };
    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', username);
    await p.type('input[name="password"]', password);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    return { ctx, p };
}
async function impersonate(p, username) {
    await p.bringToFront();
    await p.goto(BASE + '/admin/users?q=' + encodeURIComponent(username), { waitUntil: 'networkidle0' });
    const btn = await p.$('button[data-um-impersonate][data-um-username="' + username + '"]');
    if (!btn) return false;
    await btn.click();
    await p.waitForSelector('dialog[data-um-dialog][open]');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-um-confirm]')]);
    return true;
}
const returnToAdmin = (p) => Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-um-return]')]);
const closeOrder58Tabs = async (browser, keep) => {
    for (const t of browser.targets()) {
        if (t.type() === 'page' && /order58\.com/.test(t.url())) { const tp = await t.page(); if (tp && tp !== keep) await tp.close(); }
    }
};
async function start(browser, p) {
    const sel = 'form[action$="/' + O + '/train"] button';
    await p.click(sel);
    await wait(1500);
    // A first press may only settle the microphone permission in the listing tab; the next opens the panel.
    if (!(await p.evaluate(() => !!window.__aotPanel && window.__aotPanel.state() !== 'closed'))) await p.click(sel);
    await wait(3000);
    const urls = browser.targets().filter((t) => t.type() === 'page').map((t) => t.url());
    await closeOrder58Tabs(browser, p);
    await p.bringToFront();
    return urls;
}
const statusOn = (p, url) => p.evaluate(async (u) => { const r = await fetch(u, { headers: { Accept: 'application/json' }, redirect: 'manual' }); return r.type === 'opaqueredirect' ? 'redirect' : r.status; }, url);
const demoFile = (order, demoId) => {
    const now = Math.floor(Date.now() / 1000);
    const demo = Object.assign({}, fx.demoTemplate, { id: demoId, is_test: 1, created_at: now, updated_at: now });
    demo.items = (fx.demoTemplate.items || []).map((i) => Object.assign({}, i, { order_id: demoId }));
    fs.writeFileSync(path.join(DEMO_DIR, order + '-' + demoId + '.json'), JSON.stringify(demo));
};

/** One reader: open the panel from their listing, check attribution and the mount, then complete or cancel. */
async function reader(browser, p, label, mount, actor, opts = {}) {
    console.log(label + ':');
    await p.goto(BASE + mount + '?store=' + S, { waitUntil: 'networkidle0' });
    check('the listing allows the microphone and supports the panel', await p.evaluate(() => document.featurePolicy.allowsFeature('microphone') && 'documentPictureInPicture' in window && window.isSecureContext), pathOf(p));
    const tabs = await start(browser, p);
    const attempt = await p.evaluate(() => window.__aotPanel && window.__aotPanel.attempt());
    const text = (await pip(p)) || '';
    check('Start Training opens the floating panel for this order and tries the call by itself (here the voice service is unreachable, so it offers Connect call)', /AI Customer/.test(text) && /Connection failed|Connecting…/.test(text) && !/Start Call/.test(text) && (await p.evaluate(() => window.documentPictureInPicture.window.document.querySelector('.aot-pip__menu').textContent)).includes('Order #' + O), text.replace(/\s+/g, ' ').slice(0, 110));
    check('…the Practice Order in a new tab, and the listing stays', tabs.some((u) => /^https:\/\/aot-trainee-e2e\.order58\.com\/admin\/demo\/order\/make\//.test(u)) && pathOf(p) === mount, tabs.filter((u) => /order58/.test(u)).join(' | '));
    const r = attempt ? row(attempt) : '';
    const [status, type, id, imp, practice] = r.split('|');
    check('the session is attributed to ' + actor.type + ' ' + actor.id + (opts.impersonating ? ' and stamped with the impersonation session' : ''),
        status === 'OPEN' && type === actor.type && id === String(actor.id) && practice === '1' && (opts.impersonating ? imp !== '-' : imp === '-'), r);
    check('the light check answers on this mount', (await statusOn(p, mount + '/session/' + attempt + '/status')) === 200);
    if (opts.complete) {
        demoFile(O, fx.demoId);
        // The listing is the tab in front: once the result is saved it opens there by itself.
        const opened = p.waitForNavigation({ waitUntil: 'networkidle0', timeout: 20000 }).then(() => true, () => false);
        await p.evaluate(() => window.__aotPanel.pollNow());
        const navigated = await opened;
        const score = sql("SELECT score FROM ai_training_attempts WHERE public_id='" + attempt + "'");
        check('a new demo-order file completes it once with the existing scoring', row(attempt).startsWith('COMPLETED|') && score !== '' && score !== 'NULL', score);
        check('…and its result opens automatically in the listing tab (the Original vs Practice Order comparison)', navigated && pathOf(p) === mount + '/attempt/' + attempt + '/result' && !!(await p.$('.ot-books')), pathOf(p));
        await p.goto(BASE + mount + '?store=' + S, { waitUntil: 'networkidle0' });
        const cell = await p.evaluate((o) => { const tr = document.querySelector('form[action$="/' + o + '/train"]').closest('tr'); const c = tr.querySelector('[data-aot-score]'); const t = tr.querySelector('[data-aot-call-time]'); return c ? { score: c.textContent.trim(), time: t ? t.textContent.trim() : null } : null; }, O);
        check('the agent-mount listing shows that score, and Call Time for the same attempt (no connected call here: —)', cell !== null && cell.score.includes(String(+score)) && cell.time === '—', JSON.stringify(cell));
    } else {
        // The trainee's submitted order is still in the folder. Another person's practice must not take it
        // ("belongs to another practice"), and the same person's next training must not count it twice.
        await p.evaluate(() => window.__aotPanel.pollNow());
        await wait(3000);
        const said = ((await pip(p)) || '').replace(/\s+/g, ' ');
        check('the earlier submitted order (still in the folder) does not complete this training', !row(attempt).startsWith('COMPLETED') && (opts.expect ? said.includes(opts.expect) : true), row(attempt) + (opts.expect ? ' / ' + (said.match(/[^.]*(?:another practice|already counted)[^.]*/) || [''])[0].trim() : ''));
        await pipClick(p, 'Cancel Training');
        await wait(300);
        await pipClick(p, 'Press again to cancel');
        for (let i = 0; i < 20 && !row(attempt).startsWith('CANCELLED'); i++) await wait(300);
        check('Cancel Training cancels it', row(attempt).startsWith('CANCELLED'), row(attempt));
    }
    await p.evaluate(() => { const w = window.documentPictureInPicture.window; if (w) w.close(); });
    await wait(500);
    return attempt;
}

(async () => {
    fs.mkdirSync(DEMO_DIR, { recursive: true });
    for (const f of fs.readdirSync(DEMO_DIR)) fs.rmSync(path.join(DEMO_DIR, f));
    fs.writeFileSync(USERS_FILE, JSON.stringify(fx.mock));
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--use-fake-ui-for-media-stream', '--use-fake-device-for-media-stream', '--host-resolver-rules=MAP *.order58.com ~NOTFOUND , MAP *.openai.com ~NOTFOUND'] });
    const errors = [];
    let watched = false;
    const watch = (p) => { if (!watched) { watched = true; p.on('pageerror', (e) => errors.push(e.message)); } };
    try {
        const tr = await signIn(browser, '__kf_e2e_tr_trainee__'); watch(tr.p);
        await reader(browser, tr.p, 'Trainee (signed in through Order58)', '/agent/ai-training', { type: 'TRAINEE', id: U.__kf_e2e_tr_trainee__.admin_id }, { complete: true });
        await tr.ctx.close();

        const traineeDone = sql("SELECT public_id FROM ai_training_attempts WHERE actor_type='TRAINEE' AND status='COMPLETED' AND account_id=" + S + ' ORDER BY id DESC LIMIT 1');
        const ag = await signIn(browser, '__kf_e2e_tr_agent__'); watch(ag.p);
        await ag.p.goto(BASE + '/agent/ai-training?store=' + S, { waitUntil: 'networkidle0' });
        const forged = await ag.p.evaluate(async (u) => { const t = document.querySelector('input[name="_csrf"]').value; const out = {}; for (const a of ['cancel', 'finish', 'call-done']) { const r = await fetch(u + a, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-Token': t }, body: new FormData() }); out[a] = r.status; } return out; }, '/agent/ai-training/session/' + traineeDone + '/');
        check('another user\'s session cannot be cancelled, finished or written through direct requests (404, row unchanged)', forged.cancel === 404 && forged.finish === 404 && forged['call-done'] === 404 && sql("SELECT status FROM ai_training_attempts WHERE public_id='" + traineeDone + "'") === 'COMPLETED', JSON.stringify(forged));
        await reader(browser, ag.p, 'Agent (signed in through Order58)', '/agent/ai-training', { type: 'AGENT', id: U.__kf_e2e_tr_agent__.admin_id });
        check('an agent cannot use the staff mount\'s status address', (await statusOn(ag.p, '/ai-training/session/' + '0'.repeat(32) + '/status')) !== 200);
        await ag.ctx.close();

        const op = await signIn(browser, '__kf_e2e_tr_operation__'); watch(op.p);
        await reader(browser, op.p, 'Operation user (signed in through Order58)', '/ai-training', { type: 'OPERATION', id: U.__kf_e2e_tr_operation__.admin_id });
        await op.ctx.close();

        const ad = await signIn(browser, fx.admin, fx.adminPassword); watch(ad.p);
        check('Login as User (trainee) works', await impersonate(ad.p, '__kf_e2e_tr_trainee__'), pathOf(ad.p));
        await reader(browser, ad.p, 'Administrator impersonating the trainee', '/agent/ai-training', { type: 'TRAINEE', id: U.__kf_e2e_tr_trainee__.admin_id }, { impersonating: true, expect: 'already counted' });
        await returnToAdmin(ad.p);
        check('Login as User (agent) works', await impersonate(ad.p, '__kf_e2e_tr_agent__'), pathOf(ad.p));
        await reader(browser, ad.p, 'Administrator impersonating the agent', '/agent/ai-training', { type: 'AGENT', id: U.__kf_e2e_tr_agent__.admin_id }, { impersonating: true });
        await returnToAdmin(ad.p);
        check('Return to Admin lands back in the administrator area', pathOf(ad.p).startsWith('/admin'), pathOf(ad.p));
        await ad.ctx.close();
        check('no script errors', errors.length === 0, errors.join(' || '));
    } catch (e) {
        failures++;
        console.log('  FAIL  crashed: ' + e.message);
    } finally {
        await browser.close();
    }
    console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
    process.exit(failures ? 1 : 0);
})();
