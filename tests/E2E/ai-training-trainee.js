/*
 * Order58 sign-in, roles and AI Order Training access — trainees especially — in real Chrome, through the real
 * /login form, against a local stand-in for the Order58 sign-in APIs. Test database only; no OpenAI call
 * (the voice endpoint is exercised only up to its own validation) and no request to the real Order58.
 *
 * Covers: active / disabled / inactive agents, trainees and operation users on BOTH sign-in paths; a wrong
 * password; sign-in following Order58 when the local order58_agents table disagrees or has no row (the table is
 * never read at sign-in); the fallback refusing a disabled account the local table calls active, an ambiguous
 * username, an account Order58 does not know, and staying shut when Order58 cannot be asked; the original
 * Practice Orders / Order Testing gates still revoking on their local-table checks; the trainee sidebar, landing
 * page and every refused address; the whole training workflow with TRAINEE attribution; own-results-only; the
 * listing's month and day and its own-latest Score column (agent mount only); the
 * trainee → agent transition keeping access to (and the TRAINEE label of) earlier attempts; login tracking;
 * logout; and the administrator, agent and operation areas unchanged.
 *
 *   KF_FIXTURES=/tmp/kf-trainee.json KF_MOCK_USERS=/tmp/kf-trainee-users.json KF_DEMO_DIR=/tmp/kf-trainee-demo
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-trainee.php > "$KF_FIXTURES"
 *   KF_MOCK_USERS=$KF_MOCK_USERS php -S 127.0.0.1:8099 tests/E2E/mock-order58-auth.php &
 *   DB_NAME=knowledge_forge_test ORDER_TESTING_DEMO_ORDERS_DIR=$KF_DEMO_DIR \
 *     ORDER58_API_BASE_URL=http://127.0.0.1:8099 ORDER58_API_TOKEN=e2e-dummy-token ORDER58_API_MAX_RETRIES=0 \
 *     ORDER58_VALIDATE_API_URL=http://127.0.0.1:8099/validate ORDER58_VALIDATE_API_TOKEN=e2e-dummy-token \
 *     OPENAI_API_KEY=sk-local-test AI_TRAINING_REALTIME_BASE_URL=http://127.0.0.1:9/v1 PHP_CLI_SERVER_WORKERS=4 \
 *     php -S 127.0.0.1:8080 -t public public/index.php &
 *   (the two voice overrides make any call fail at once: Start Training connects the call by itself in the panel)
 *   (cd tests/E2E && KF_FIXTURES=... KF_MOCK_USERS=... KF_DEMO_DIR=... node ai-training-trainee.js)
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-trainee.php --cleanup
 *
 * The env overrides point Knowledge Forge at the stand-in with a dummy token for that process only; the
 * stand-in refuses any other token, so a real credential can never be sent and pass.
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
const until = async (fn, ms) => { const end = Date.now() + ms; for (;;) { const v = await fn(); if (v) return v; if (Date.now() > end) return null; await wait(150); } };
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
const id = (u) => U[u].admin_id;
const activity = (u) => { const r = sql('SELECT user_type, login_count, first_login_at, last_login_at FROM agent_login_activity WHERE agent_admin_id=' + id(u)); return r === '' ? null : (([t, c, f, l]) => ({ type: t, count: +c, first: f, last: l }))(r.split('\t')); };
const writeMockUsers = () => fs.writeFileSync(USERS_FILE, JSON.stringify(fx.mock));
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + detail + ']')); if (!ok) failures++; };
const pathOf = (p) => new URL(p.url()).pathname;

async function signIn(browser, username, password = PW) {
    const ctx = await browser.createBrowserContext();
    const p = await ctx.newPage();
    p.on('dialog', (d) => d.accept());
    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', username);
    await p.type('input[name="password"]', password);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    return { ctx, p };
}
async function go(p, url) { const r = await p.goto(BASE + url, { waitUntil: 'networkidle0' }); return { path: pathOf(p), status: r ? r.status() : 0 }; }
const text = (p) => p.evaluate(() => document.body.innerText);
const sidebar = (p) => p.evaluate(() => ({
    items: [...document.querySelectorAll('.sidebar__nav .sidebar__link span:last-child')].map((e) => e.textContent.trim()).join('|'),
    brand: (document.querySelector('.sidebar__brand span:last-child') || {}).textContent,
    role: (document.querySelector('.sidebar__user-role') || {}).textContent,
    name: (document.querySelector('.sidebar__user-name') || {}).textContent,
}));
const postFrom = (p, url, fields) => p.evaluate(async (url, fields) => {
    const f = document.querySelector('input[name="_csrf"]');
    const r = await fetch(url, { method: 'POST', body: new URLSearchParams(Object.assign({ _csrf: f ? f.value : '' }, fields || {})), credentials: 'same-origin' });
    return { status: r.status, path: new URL(r.url).pathname };
}, url, fields);
const startTraining = async (p) => {
    await go(p, '/agent/ai-training?store=' + S);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form[action$="/' + O + '/train"] button')]);
    return (pathOf(p).match(/session\/([0-9a-f]{32})$/) || [])[1];
};
const HOME = { agent: '/agent', trainee: '/agent/ai-training', operation: '/order-testing' };
// The AI Order Training listing as one reader sees it: the headings, and the fixture order's cells. The Trainee
// Panel has its own columns (2026-12-14), so the score and call time are read by their data attributes there.
const listing = async (p, mount) => {
    await go(p, mount + '?store=' + S);
    return p.evaluate((o) => {
        const heads = [...document.querySelectorAll('.aot-table thead th')].map((th) => th.textContent.trim());
        const row = [...document.querySelectorAll('.aot-table tbody tr')].find((tr) => (tr.querySelector('td') || { textContent: '' }).textContent.includes('#' + o));
        const cells = row ? [...row.querySelectorAll('td')] : [];
        const at = heads.indexOf('Score');
        return {
            heads: heads.join('|'),
            number: cells.length ? cells[0].innerText.replace(/\s+/g, ' ').trim() : '',
            date: row && row.querySelector('.aot-order-date') ? row.querySelector('.aot-order-date').textContent.trim() : null,
            score: row && row.querySelector('[data-aot-score]') ? row.querySelector('[data-aot-score]').textContent.trim() : (at >= 0 ? '' : null),
            time: row && row.querySelector('[data-aot-call-time]') ? row.querySelector('[data-aot-call-time]').textContent.trim() : null,
            results: row && row.querySelector('[data-aot-results]') ? row.querySelector('[data-aot-results]').textContent.replace(/\s+/g, ' ').trim() : '',
            status: row && row.querySelector('[data-tr-status]') ? row.querySelector('[data-tr-status]').textContent.trim() : null,
            button: row && row.querySelector('[data-aot-train-label]') ? row.querySelector('[data-aot-train-label]').textContent.trim() : null,
        };
    }, O);
};
const DAY = new Date(fx.demoTemplate.created_at * 1000).toLocaleDateString('en-US', { timeZone: 'America/New_York', month: 'short', day: 'numeric' });
// The agent and the trainee read the same pages (2026-12-14).
const PANEL_HEADS = 'Order|Restaurant|Type|Amount|Status|Latest score|History|Training';
const STAFF_HEADS = 'Order|Store|Type|Total Amount|Training|Results';
// Extra attempts on the fixture order, written straight to the test database (finishing `minutes` from now)
// to play several tries without several calls; removed again by dropAdded().
const MARK = '__kf_e2e_score__';
const addAttempt = (type, actor, status, score, minutes) => sql('INSERT INTO ai_training_attempts (public_id, source, account_id, source_order_id, actor_type, actor_id, actor_name, status, expected_json, scenario_json, state_json, transcript_json, score, finished_at, created_at, updated_at) '
    + "VALUES (REPLACE(UUID(),'-',''), 'original', " + S + ', ' + O + ", '" + type + "', " + actor + ", '" + MARK + "', '" + status + "', '{}', '{}', '{}', '[]', "
    + (score === null ? 'NULL' : score) + ', ' + (minutes === null ? 'NULL' : 'UTC_TIMESTAMP() + INTERVAL ' + minutes + ' MINUTE') + ', UTC_TIMESTAMP(), UTC_TIMESTAMP())');
const dropAdded = () => sql("DELETE FROM ai_training_attempts WHERE actor_name='" + MARK + "'");

(async () => {
    writeMockUsers();
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1'] });

    console.log('1. Sign-in matrix — both Order58 paths, every role and status:');
    for (const [u, info] of Object.entries(U)) {
        if (!/^__kf_e2e_tr_(fb_)?(agent|trainee|operation)(_disabled|_inactive)?__$/.test(u)) continue;
        const { ctx, p } = await signIn(browser, u);
        const label = u.replace(/__kf_e2e_tr_|__/g, '') + ' (' + info.path + ')';
        if (info.status === 'active') {
            const a = activity(u);
            check(label + ' signs in to their own area, login recorded as ' + info.user_type.toUpperCase(), pathOf(p) === HOME[info.user_type] && a && a.type === info.user_type.toUpperCase() && a.count === 1, pathOf(p) + ' ' + JSON.stringify(a));
        } else {
            const msg = (await text(p)).includes('Invalid username or password.');
            const r = await go(p, HOME[info.user_type]);
            check(label + ' is refused: no session, no login record', msg && r.path === '/login' && activity(u) === null, r.path);
        }
        await ctx.close();
    }
    {
        const { ctx, p } = await signIn(browser, '__kf_e2e_tr_agent__', 'wrong-password');
        check('a wrong password is refused and not recorded', pathOf(p) === '/login' && activity('__kf_e2e_tr_agent__').count === 1);
        await ctx.close();
    }

    console.log('2. Order58 decides — the local order58_agents table never overrides it, and is not needed:');
    {
        let s = await signIn(browser, '__kf_e2e_tr_mirror_conflict_role__');
        let sb = await sidebar(s.p);
        check('Order58 says active trainee, local table says disabled agent → signs in as a Trainee', pathOf(s.p) === '/agent/ai-training' && sb.role === 'Trainee' && sb.items === 'AI Order Training|My Training Results' && sb.brand === 'Trainee Panel', pathOf(s.p) + ' ' + JSON.stringify(sb));
        await go(s.p, '/agent/ai-training?store=' + S);
        check('…and AI Order Training works for them — the gate does not read the local table', !!(await s.p.$('form[action$="/' + O + '/train"]')));
        check('…recorded as TRAINEE', (activity('__kf_e2e_tr_mirror_conflict_role__') || {}).type === 'TRAINEE');
        await s.ctx.close();
        s = await signIn(browser, '__kf_e2e_tr_mirror_conflict_status__');
        sb = await sidebar(s.p);
        check('Order58 says active agent, local table says disabled → signs in as an Agent; Store Chat and Rule Chat work', pathOf(s.p) === '/agent' && sb.role === 'Agent' && (await go(s.p, '/agent/rule-chat')).path === '/agent/rule-chat', pathOf(s.p));
        check('…the original Practice Orders gate keeps its own local-table check (unchanged)', (await go(s.p, '/agent/practice-orders')).path === '/login');
        await s.ctx.close();
        s = await signIn(browser, '__kf_e2e_tr_not_in_mirror__');
        check('a trainee with no local-table row signs in (primary) and can start training', pathOf(s.p) === '/agent/ai-training' && !!(await startTraining(s.p)) && (activity('__kf_e2e_tr_not_in_mirror__') || {}).type === 'TRAINEE');
        await s.ctx.close();
        s = await signIn(browser, '__kf_e2e_tr_fb_not_in_mirror__');
        check('an agent with no local-table row signs in through the fallback (identity from Order58)', pathOf(s.p) === '/agent' && (activity('__kf_e2e_tr_fb_not_in_mirror__') || {}).type === 'AGENT', pathOf(s.p));
        await s.ctx.close();
        for (const [u, label] of [
            ['__kf_e2e_tr_fb_mirror_says_active__', 'fallback: Order58 says disabled, local table says active'],
            ['__kf_e2e_tr_fb_ambiguous__', 'fallback: two Order58 accounts share the name, one disabled'],
            ['__kf_e2e_tr_fb_unknown__', 'fallback: the validate API accepts the password, Order58 has no such account'],
        ]) {
            s = await signIn(browser, u);
            check(label + ' → refused, no session, nothing recorded', pathOf(s.p) === '/login' && (await text(s.p)).includes('Invalid username or password.') && (!U[u] || activity(u) === null) && (await go(s.p, '/agent')).path === '/login');
            await s.ctx.close();
        }
        s = await signIn(browser, '__kf_e2e_tr_fb_identity_down__');
        check('fallback: Order58 cannot be asked who the account is → "temporarily unavailable", no session, nothing recorded', pathOf(s.p) === '/login' && /temporarily unavailable/i.test(await text(s.p)) && activity('__kf_e2e_tr_fb_identity_down__') === null);
        await s.ctx.close();
    }

    console.log('3. The trainee area — sidebar, refused pages and refused writes:');
    const trainee = await signIn(browser, '__kf_e2e_tr_trainee__');
    let p = trainee.p;
    let sb = await sidebar(p);
    check('trainee sidebar: only AI Order Training and My Training Results, Trainee Panel, their name, role Trainee', sb.items === 'AI Order Training|My Training Results' && sb.brand === 'Trainee Panel' && sb.role === 'Trainee' && sb.name === 'E2E Trainee', JSON.stringify(sb));
    {
        // Last Order Result before any training is completed: a clean empty state that leads back.
        const r = await go(p, '/agent/ai-training/last-result');
        const empty = await p.evaluate(() => ({ text: (document.querySelector('[data-aot-last-empty]') || {}).textContent || '', back: (document.querySelector('[data-aot-last-empty] a') || {}).getAttribute ? document.querySelector('[data-aot-last-empty] a').getAttribute('href') : '', active: (document.querySelector('.sidebar__link--active') || {}).textContent || '' }));
        check('the old Last Order Result address still answers (empty state, a way back), and lights Testing Results', r.status === 200 && empty.text.includes('No completed training results yet.') && empty.back === '/agent/ai-training' && empty.active.includes('My Training Results'), JSON.stringify(empty).slice(0, 160));
        const t = await go(p, '/agent/ai-training/testing-results');
        const tr = await p.evaluate(() => ({ empty: (document.querySelector('[data-aot-results-empty]') || {}).textContent || '', avg: (document.querySelector('[data-aot-average-value]') || {}).textContent || '', rows: document.querySelectorAll('[data-aot-result-row]').length, active: (document.querySelector('.sidebar__link--active') || {}).textContent || '' }));
        check('Testing Results with nothing completed: the empty state, Average Call Time 00:00, the menu entry active', t.status === 200 && tr.empty.includes('No completed training results yet.') && tr.avg.trim() === '00:00' && tr.rows === 0 && tr.active.includes('My Training Results'), JSON.stringify(tr));
    }
    const refused = ['/', '/knowledge-bases', '/admin/order58/stores', '/admin/order58/store-chat', '/admin/rule-chat', '/admin/order58/rules/readiness', '/admin/reports/chat',
        '/admin/openai-usage', '/admin/order58/agents', '/admin/order58/call-recordings', '/admin/order58/recent-calls', '/audio-to-text', '/order-testing', '/order-testing/store/' + S,
        '/practice-orders', '/admin/topics', '/ai-training', '/agent', '/agent/rule-chat', '/agent/rule-chat/rules', '/agent/practice-orders', '/agent/practice-orders/store/' + S];
    const leaks = [];
    for (const u of refused) { const r = await go(p, u); if (r.path !== '/agent/ai-training') leaks.push(u + '→' + r.path); }
    check(refused.length + ' restricted pages all refused', leaks.length === 0, leaks.join(', ') || 'none reachable');
    const jobs = sql('SELECT COUNT(*) FROM ai_training_sync_jobs');
    const writes = [['/ai-training/sync', { dates: '2026-12-01' }], ['/order-testing/sync-demo-orders', {}], ['/admin/order58/sync', {}], ['/admin/openai-usage/sync', {}],
        ['/agent/rule-chat', { question: 'x' }], ['/order-testing/settings/default-provider', { provider: 'whisper' }]];
    const wleaks = [];
    for (const [u, f] of writes) { const x = await postFrom(p, u, f); if (x.path !== '/agent/ai-training') wleaks.push(u + '→' + x.path); }
    check(writes.length + ' restricted POSTs refused, nothing executed', wleaks.length === 0 && sql('SELECT COUNT(*) FROM ai_training_sync_jobs') === jobs && sql('SELECT COUNT(*) FROM conversations WHERE agent_admin_id=' + id('__kf_e2e_tr_trainee__')) === '0', wleaks.join(', '));
    check('a store outside the practice scope is a 404', (await go(p, '/agent/ai-training/order/original/987655900/1')).status === 404);

    console.log('4. AI Order Training as a trainee — the whole workflow, recorded as TRAINEE:');
    const agent = await signIn(browser, '__kf_e2e_tr_agent__');
    const agentAttempt = await startTraining(agent.p);
    check('(an agent starts one too, recorded as AGENT)', sql("SELECT actor_type FROM ai_training_attempts WHERE public_id='" + agentAttempt + "'") === 'AGENT');
    // A counted attempt: its first AI call connected (simulated on the row — no voice call here). A session
    // that was only opened is a draft and never appears in anyone's results history.
    sql("UPDATE ai_training_attempts SET call_started_at=UTC_TIMESTAMP(), call_status='ENDED', state_json=JSON_SET(state_json, '$.connects', 1) WHERE public_id='" + agentAttempt + "'");
    const mine = await startTraining(p);
    check('trainee starts a session, recorded as TRAINEE with their name', !!mine && sql("SELECT CONCAT(actor_type,'|',actor_id,'|',actor_name) FROM ai_training_attempts WHERE public_id='" + mine + "'") === 'TRAINEE|' + id('__kf_e2e_tr_trainee__') + '|E2E Trainee');
    const policy = ((await p.goto(p.url(), { waitUntil: 'networkidle0' })).headers()['permissions-policy']) || '';
    check('the session page allows the microphone', policy.includes('microphone=(self)'));
    const urls = await p.evaluate(() => JSON.parse(document.querySelector('[data-urls]').getAttribute('data-urls')));
    const call = (u, body, type) => p.evaluate(async (u, body, type) => {
        const f = document.querySelector('input[name="_csrf"]');
        const init = { method: 'POST', headers: { 'X-CSRF-Token': f.value, Accept: 'application/json' } };
        if (type) { init.body = body; init.headers['Content-Type'] = type; } else { init.body = new FormData(); Object.entries(body).forEach(([k, v]) => init.body.append(k, v)); }
        const r = await fetch(u, init);
        return { status: r.status, body: await r.json().catch(() => ({})) };
    }, u, body, type);
    const tool = await call(urls.tool, { name: 'next_order_item' });
    check('the AI customer\'s item tool answers (local, not OpenAI)', tool.status === 200 && !!(tool.body.output || {}).item, JSON.stringify(tool.body.output || {}).slice(0, 80));
    const connect = await call(urls.connect, 'not-an-offer', 'application/sdp');
    check('the voice endpoint is reached and stops at its own validation (no paid call)', connect.status === 422, connect.status);
    const tab = new Promise((res) => browser.once('targetcreated', (t) => res(t)));
    await p.click('[data-session-practice]');
    const t = await Promise.race([tab, wait(6000)]);
    if (t) { const tp = await t.page(); if (tp) await tp.close(); }
    await wait(1200);
    check('the Practice Order is recorded as TRAINEE', sql('SELECT COUNT(*) FROM order_testing_attempts WHERE store_source_id=' + S + " AND initiated_by_type='TRAINEE' AND initiated_by_id=" + id('__kf_e2e_tr_trainee__')) === '1');
    const demo = Object.assign({}, fx.demoTemplate, { id: fx.demoId, is_test: 1, created_at: Math.floor(Date.now() / 1000), updated_at: Math.floor(Date.now() / 1000) });
    demo.items = fx.demoTemplate.items.slice(0, -1).map((i) => Object.assign({}, i, { order_id: fx.demoId }));
    fs.mkdirSync(DEMO_DIR, { recursive: true });
    fs.writeFileSync(path.join(DEMO_DIR, O + '-' + fx.demoId + '.json'), JSON.stringify(demo));
    const done = p.waitForNavigation({ waitUntil: 'networkidle0', timeout: 25000 }).then(() => true, () => false);
    await p.click('[data-session-finish]');
    check('Finish scores it and opens the result', (await done) && /\/agent\/ai-training\/attempt\/[0-9a-f]{32}\/result$/.test(pathOf(p)), pathOf(p));
    const shown = (await p.$eval('.ot-score__value', (e) => e.textContent.trim()).catch(() => ''));
    const stored = sql("SELECT score FROM ai_training_attempts WHERE public_id='" + mine + "'").replace(/\.0$/, '');
    check('the result is the Manage Orders-style comparison: two invoices and the overall match score', !!(await p.$('.ot-books .ot-book--original')) && !!(await p.$('.ot-books .ot-book--demo')), shown);
    check('…whose overall is the unchanged training score', shown === stored + '%', shown + ' vs stored ' + stored);
    check('…with a Missing from demo verdict, and no section-wise percentages (only the overall score, 2026-12-10)', (await text(p)).includes('Missing from demo') && (await p.$$('.ot-sscore')).length === 0);
    const receiptHref = await p.$eval('a[href$="/receipt"]', (a) => a.getAttribute('href')).catch(() => '');
    check('View Receipt stays inside AI Order Training', receiptHref.endsWith('/agent/ai-training/attempt/' + mine + '/receipt'), receiptHref);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('a[href$="/receipt"]')]);
    check('the receipt comparison: two receipts, summary chips, the Missing from demo row', !!(await p.$('.rc-pair')) && !!(await p.$('[data-rc-summary]')) && (await text(p)).includes('Missing from demo'), pathOf(p));
    const back = await p.$eval('.page-header__actions a', (a) => a.getAttribute('href')).catch(() => '');
    check('Back to Order Comparison returns to this attempt\'s comparison', back.endsWith('/agent/ai-training/attempt/' + mine + '/result'), back);
    await go(p, '/agent/ai-training/attempt/' + mine + '/result');
    await go(p, '/agent/ai-training/order/original/' + S + '/' + O + '/results');
    const links = await p.evaluate(() => [...document.querySelectorAll('a[href*="/attempt/"]')].map((a) => a.getAttribute('href')).join(' '));
    check('their results list shows their attempt and not the agent\'s', links.includes(mine) && !links.includes(agentAttempt));
    check('another user\'s result, receipt and session are 404', (await go(p, '/agent/ai-training/attempt/' + agentAttempt + '/result')).status === 404 && (await go(p, '/agent/ai-training/attempt/' + agentAttempt + '/receipt')).status === 404 && (await go(p, '/agent/ai-training/session/' + agentAttempt)).status === 404);
    check('and the agent cannot open the trainee\'s result or receipt either', (await go(agent.p, '/agent/ai-training/attempt/' + mine + '/result')).status === 404 && (await go(agent.p, '/agent/ai-training/attempt/' + mine + '/receipt')).status === 404);
    check('a manipulated attempt id is a 404', (await go(p, '/agent/ai-training/attempt/' + 'f'.repeat(32) + '/receipt')).status === 404);
    {
        const r = await go(p, '/agent/ai-training/last-result');
        const page = await p.evaluate(() => ({ receipt: (document.querySelector('a[href$="/receipt"]') || {}).getAttribute ? document.querySelector('a[href$="/receipt"]').getAttribute('href') : '', books: !!document.querySelector('.ot-books .ot-book--original') && !!document.querySelector('.ot-books .ot-book--demo'), score: (document.querySelector('.ot-score__value') || {}).textContent || '', active: (document.querySelector('.sidebar__link--active') || {}).textContent || '' }));
        check('the old Last Order Result address still opens their latest completed result (same page and score)', r.status === 200 && page.books && page.receipt.endsWith('/agent/ai-training/attempt/' + mine + '/receipt') && page.score.trim() === stored + '%' && page.active.includes('My Training Results'), JSON.stringify(page));
        const other = await go(agent.p, '/agent/ai-training/last-result');
        check('…and only ever their own: the agent (no completed training) gets the empty state, never the trainee\'s result', other.status === 200 && (await text(agent.p)).includes('No completed training results yet.') && !(await agent.p.$('.ot-books')));
    }
    {
        // Testing Results: their own completed attempt, grouped by order, the Average Call Time, View Details in a dialog.
        await go(p, '/agent/ai-training/testing-results');
        const calls = Number(sql("SELECT IFNULL(call_seconds, 0) FROM ai_training_attempts WHERE public_id='" + mine + "'"));
        const want = String(Math.floor(calls / 60)).padStart(2, '0') + ':' + String(calls % 60).padStart(2, '0');
        const tr = await p.evaluate(() => ({ head: [...document.querySelectorAll('[data-aot-testing-results] thead th')].map((th) => th.textContent.trim()).join('|'), rows: [...document.querySelectorAll('[data-aot-result-row]')].map((r) => r.getAttribute('data-aot-result-row')), groups: document.querySelectorAll('[data-aot-result-group]').length, order: (document.querySelector('[data-aot-result-group] td[data-label="Order"]') || {}).textContent || '', score: (document.querySelector('[data-aot-result-score]') || {}).textContent || '', avg: (document.querySelector('[data-aot-average-value]') || {}).textContent || '', date: (document.querySelector('[data-aot-result-date]') || {}).textContent || '', total: (document.querySelector('[data-aot-result-total]') || {}).textContent || '' }));
        const demoTotal = sql("SELECT IFNULL(d.total_amount, '') FROM ai_training_attempts a JOIN order_testing_demo_orders d ON d.id = a.demo_order_id WHERE a.public_id='" + mine + "'");
        check('Total Amount is that attempt\'s own Practice Order total (two decimals), not the original order\'s', demoTotal === '' ? tr.total.trim() === '—' : tr.total.trim() === '$' + Number(demoTotal).toFixed(2), tr.total + ' vs ' + demoTotal);
        check('My Training Results lists their own completed attempt (never the agent\'s): order, restaurant, score, call time, their total, when, details', tr.head === 'Order|Restaurant|Score|Call time|Your total|Practiced|Details' && tr.rows.length === 1 && tr.rows[0] === mine && !tr.rows.includes(agentAttempt) && tr.groups === 1 && tr.order.includes('#' + O) && tr.score.trim() === stored + '%' && / UTC$/.test(tr.date.trim()), JSON.stringify(tr));
        // Owner, 2026-12-10: the original order's total is no longer printed under the order number (Total Amount stays).
        const orderCell = await p.evaluate((id) => (document.querySelector('[data-aot-result-row="' + id + '"] [data-label="Order"]') || {}).textContent || '', mine);
        check('the Order No. cell shows the number (and attempt count) only — no "Order total" line under it', /#\d+/.test(orderCell) && !/Order total/i.test(orderCell) && !(await p.$('[data-aot-order-total]')), orderCell.replace(/\s+/g, ' ').trim());
        check('the Average Call Time is that attempt\'s recorded call time', calls === 0 ? tr.avg.trim() === '00:00' : tr.avg.trim() === want, tr.avg + ' vs ' + want);
        await p.click('[data-aot-result-row="' + mine + '"] [data-aot-result-open]');
        const shown = await until(() => p.evaluate(() => { const d = document.querySelector('[data-aot-result-dialog]'); const f = d && d.querySelector('iframe'); const doc = f && f.contentDocument; // Shown, not merely loaded: the page sets the frame visible only once it recognises a result (b7b4615).
            return d && d.open && doc && !f.hidden && d.querySelector('[data-aot-result-error]').hidden && doc.querySelector('.ot-books .ot-book--demo') ? { path: location.pathname, score: (doc.querySelector('.ot-score__value') || {}).textContent || '', sidebar: !!doc.querySelector('.sidebar') } : null; }), 8000);
        check('View Details opens THAT attempt\'s comparison in a dialog on this page (same score, no panel inside, the listing stays)', !!shown && shown.path === '/agent/ai-training/testing-results' && shown.score.trim() === stored + '%' && !shown.sidebar, JSON.stringify(shown));
        await p.click('[data-aot-result-close]');
        const closed = await p.evaluate(() => { const d = document.querySelector('[data-aot-result-dialog]'); return !d.open && d.querySelector('iframe').getAttribute('src') === 'about:blank' && location.pathname === '/agent/ai-training/testing-results'; });
        check('Close shuts the dialog and empties it; the listing is still there', closed);
        check('another user\'s attempt is a 404 inside the dialog address too', (await go(p, '/agent/ai-training/attempt/' + agentAttempt + '/result?embed=1')).status === 404);
        await go(agent.p, '/agent/ai-training/testing-results');
        check('the agent (nothing completed) sees no results — never the trainee\'s', (await agent.p.evaluate(() => document.querySelectorAll('[data-aot-result-row]').length)) === 0 && (await text(agent.p)).includes('No completed training results yet.'));
    }
    check('the trainee cannot reach the staff mount of the receipt', (await go(p, '/ai-training/attempt/' + mine + '/receipt')).path === '/agent/ai-training');
    check('…nor the Manage Orders comparison or receipt of the same Practice Order', (await go(p, '/order-testing/store/' + S + '/order/' + O + '/demo/' + fx.demoId)).path === '/agent/ai-training' && (await go(p, '/order-testing/store/' + S + '/order/' + O + '/demo/' + fx.demoId + '/receipt')).path === '/agent/ai-training');
    const own = await go(agent.p, '/agent/ai-training/attempt/' + agentAttempt + '/receipt');
    check('an incomplete attempt\'s receipt says it is not available yet', own.status === 200 && (await text(agent.p)).includes('available once this training is completed'));
    console.log('4a. The Trainee Panel — status tabs, filters, summary and what to check:');
    {
        const tabs = () => p.evaluate(() => Object.fromEntries([...document.querySelectorAll('[data-tr-tab]')].map((a) => [a.getAttribute('data-tr-tab'), Number(a.querySelector('.tr-tabs__count').textContent.replace(/\D/g, ''))])));
        const rows = () => p.evaluate(() => [...document.querySelectorAll('.tr-table tbody tr')].map((tr) => (tr.querySelector('td').textContent.match(/#(\d+)/) || [])[1]));
        await go(p, '/agent/ai-training?store=' + S);
        let c = await tabs();
        check('the status tabs count their own orders: one, completed', c.all === 1 && c.completed === 1 && c.not_started === 0 && c.in_progress === 0 && c.cancelled === undefined, JSON.stringify(c));
        const stats = await p.evaluate(() => Object.fromEntries([...document.querySelectorAll('[data-tr-stat]')].map((e) => [e.getAttribute('data-tr-stat'), e.textContent.trim()])));
        check('the summary is their own training so far: one completed, its score, nothing unfinished', stats.trainings === '1' && stats.score === stored + '%' && stats.unfinished === undefined, JSON.stringify(stats));
        await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-tr-tab="completed"]')]);
        check('the Completed tab lists it and keeps the other filter', (await rows()).join() === String(O) && /training=completed/.test(p.url()) && new URL(p.url()).searchParams.get('store') === String(S) && (await p.$eval('[data-tr-tab="completed"]', (e) => e.getAttribute('aria-current'))) === 'page', p.url());
        await go(p, '/agent/ai-training?training=not_started&store=' + S);
        check('the Not Started tab is empty and says why, with a way on', (await rows()).length === 0 && /No orders match these filters/.test(await text(p)) && !!(await p.$('[data-tr-empty] a')));
        await go(p, '/agent/ai-training?training=bogus&store=' + S);
        check('an unknown status is no filter', (await rows()).join() === String(O));
        // A filter typed into the form keeps the tab; its chip removes only itself; Clear keeps the tab.
        await go(p, '/agent/ai-training?training=completed');
        await p.type('#aot-filter-order', String(O));
        await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-aot-filters] button[type="submit"]')]);
        let q = new URL(p.url()).searchParams;
        check('searching an order number keeps the chosen status', q.get('training') === 'completed' && q.get('order') === String(O) && (await rows()).join() === String(O), p.url());
        const chip = await p.$eval('.tr-chip', (e) => e.getAttribute('aria-label') + ' → ' + e.getAttribute('href'));
        await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-tr-clear]')]);
        q = new URL(p.url()).searchParams;
        check('each filter in use is named with its own remove link, and Clear all keeps the status tab', /Remove filter: Order #/.test(chip) && !/order=/.test(chip) && q.get('training') === 'completed' && q.get('order') === null, chip + ' / ' + p.url());
        const others = sql('SELECT COUNT(*) FROM ai_training_attempts WHERE public_id=\'' + agentAttempt + "' AND call_started_at IS NOT NULL");
        check('another person\'s unfinished training on the same order is not theirs', others === '1' && (await (async () => { await go(p, '/agent/ai-training?training=in_progress&store=' + S); return rows(); })()).length === 0);
        await go(p, '/agent/ai-training/attempt/' + mine + '/result');
        const found = await p.evaluate(() => { const s = document.querySelector('[data-tr-findings]'); return s ? { n: s.getAttribute('data-tr-findings'), text: s.innerText.replace(/\s+/g, ' ') } : null; });
        check('their result opens with what to check, in words: the product they missed', found !== null && found.n === '1' && /Missed/.test(found.text) && /is not on your order/.test(found.text), JSON.stringify(found));
        await go(p, '/agent/ai-training/testing-results?order=' + O);
        const hit = await p.$$eval('[data-aot-result-row]', (r) => r.length);
        await go(p, '/agent/ai-training/testing-results?order=999999');
        check('My Training Results can be searched by order number', hit === 1 && (await p.$$eval('[data-aot-result-row]', (r) => r.length)) === 0 && /No completed training on order #999999/.test(await text(p)));
        // The agent reads the same pages: the same tabs, filters and summary about THEIR attempts, in the Agent Panel.
        const look = (q) => q.evaluate(() => ({
            listing: !!document.querySelector('[data-tr-listing]'),
            page: !!document.querySelector('.main.tr-panel'),
            shell: !!document.querySelector('.app--trainee'),
            h1: (document.querySelector('h1') || { textContent: '' }).textContent.trim(),
            loaded: [...document.querySelectorAll('link[rel=stylesheet], script[src]')].filter((e) => /training-panel/.test(e.href || e.src)).length,
            icons: document.querySelectorAll('svg.sidebar__link-icon').length,
        }));
        await go(agent.p, '/agent/ai-training?store=' + S);
        const al = await look(agent.p);
        check('an agent reads the same listing inside the unchanged Agent Panel sidebar', al.listing && al.page && al.loaded === 2 && !al.shell && al.icons === 0, JSON.stringify(al));
        const buttons = await agent.p.$$eval('button, .btn', (x) => x.map((e) => e.textContent.trim()).join('|'));
        check('…with no Sync button and no reports button', !/Sync|Reports/.test(buttons), buttons);
        await go(agent.p, '/agent/ai-training?training=completed&store=' + S);
        const doneTab = await agent.p.$eval('[data-tr-tab="completed"]', (e) => e.getAttribute('aria-current') + e.querySelector('.tr-tabs__count').textContent);
        check('…and the status tabs count and filter their own attempts, never the trainee\'s', (await agent.p.$$('form[action$="/' + O + '/train"]')).length === 0 && doneTab === 'page0', doneTab);
        await go(agent.p, '/agent/ai-training/testing-results');
        const ar = await look(agent.p);
        check('the agent\'s results page keeps its name from their menu: Testing Results', ar.h1 === 'Testing Results' && ar.page && !ar.shell, JSON.stringify(ar));
        const elsewhere = [];
        for (const u of ['/agent', '/agent/rule-chat', '/agent/rule-chat/rules', '/agent/practice-orders']) {
            await go(agent.p, u);
            const x = await look(agent.p);
            if (x.page || x.loaded !== 0) { elsewhere.push(u); }
        }
        check('no other Agent Panel page loads the training pages\' look', elsewhere.length === 0, elsewhere.join(', '));
    }
    console.log('4b. The listing — month and day under the number, and the reader\'s own latest score:');
    let L = await listing(p, '/agent/ai-training');
    check('trainee listing: the training panel\'s columns, the order\'s status and the next action', L.heads === PANEL_HEADS && L.status === 'Completed' && L.button === 'Train Again', L.heads + ' / ' + L.status + ' / ' + L.button);
    check('…the order\'s month and day under its number — no year, time or timezone', L.date === DAY && L.number === '#' + O + ' ' + DAY && !/\d{4}|:|\b[A-Z]{3}\b/.test(L.date), L.number);
    check('…a single completed attempt shows its stored score; Results reads View Results (1)', L.score === stored + '%' && L.results === 'View Results (1)', L.score + ' vs ' + stored + ', ' + L.results);
    L = await listing(agent.p, '/agent/ai-training');
    check('an agent whose only attempt is unfinished sees — (never the trainee\'s score)', L.heads === PANEL_HEADS && L.score === '—', L.score);
    const T = id('__kf_e2e_tr_trainee__');
    addAttempt('TRAINEE', T, 'COMPLETED', 99.5, -60);
    L = await listing(p, '/agent/ai-training');
    check('an older, higher score does not replace the latest one', L.score === stored + '%', L.score);
    addAttempt('TRAINEE', T, 'COMPLETED', 12.5, 1);
    L = await listing(p, '/agent/ai-training');
    check('several completed attempts: the latest score, not the highest', L.score === '12.5%', L.score);
    // Call Time belongs to the SAME attempt as Score: the latest one's total connected time, never a sum.
    sql("UPDATE ai_training_attempts SET call_seconds=59 WHERE actor_name='" + MARK + "' AND score=99.5");
    sql("UPDATE ai_training_attempts SET call_seconds=3725 WHERE actor_name='" + MARK + "' AND score=12.5");
    L = await listing(p, '/agent/ai-training');
    check('Call Time shows the latest scored attempt\'s own talk time (1:02:05), not the older one\'s or a total', L.score === '12.5%' && L.time === '1:02:05', L.score + ' / ' + L.time);
    sql("UPDATE ai_training_attempts SET call_seconds=185 WHERE actor_name='" + MARK + "' AND score=12.5");
    L = await listing(p, '/agent/ai-training');
    check('…in minutes and seconds under an hour (03:05)', L.time === '03:05', L.time);
    addAttempt('TRAINEE', T, 'OPEN', null, null);
    addAttempt('TRAINEE', T, 'CANCELLED', 77, 3);
    addAttempt('TRAINEE', T, 'COMPLETED', null, 4);
    L = await listing(p, '/agent/ai-training');
    check('a newer open, cancelled or unscored attempt does not replace it', L.score === '12.5%', L.score);
    addAttempt('TRAINEE', T, 'COMPLETED', 0, 5);
    L = await listing(p, '/agent/ai-training');
    check('a valid zero score shows as 0%', L.score === '0%', L.score);
    L = await listing(agent.p, '/agent/ai-training');
    check('the agent still sees only their own: — and no call time', L.score === '—' && L.time === null, L.score + ' / ' + L.time);
    dropAdded();
    await go(p, '/agent/ai-training');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('.sidebar__logout button')]);
    check('sign-out lands on the login page and the session is gone', pathOf(p) === '/login' && (await go(p, '/agent/ai-training')).path === '/login');
    await trainee.ctx.close();
    {
        const before = activity('__kf_e2e_tr_trainee__');
        await wait(1100);
        const again = await signIn(browser, '__kf_e2e_tr_trainee__');
        const a = activity('__kf_e2e_tr_trainee__');
        check('another sign-in updates the same login row (count +1, first kept, last moved)', a.count === before.count + 1 && a.first === before.first && a.last > before.last && a.type === 'TRAINEE' && +sql('SELECT COUNT(*) FROM agent_login_activity WHERE agent_admin_id=' + id('__kf_e2e_tr_trainee__')) === 1, JSON.stringify(before) + ' → ' + JSON.stringify(a));
        await again.ctx.close();
    }

    console.log('5. Disabled in the local table after sign-in — only the original gates react:');
    {
        let s = await signIn(browser, '__kf_e2e_tr_revoked_agent__');
        sql("UPDATE order58_agents SET status='disable' WHERE admin_id=" + id('__kf_e2e_tr_revoked_agent__'));
        check('agent: Store Chat keeps the Order58-authenticated session (original behaviour)', (await go(s.p, '/agent')).path === '/agent');
        check('agent: the original Practice Orders gate still revokes on its local-table check', (await go(s.p, '/agent/practice-orders')).path === '/login' && (await go(s.p, '/agent')).path === '/login');
        await s.ctx.close();
        s = await signIn(browser, '__kf_e2e_tr_revoked_trainee__');
        await startTraining(s.p);
        sql("UPDATE order58_agents SET status='disable' WHERE admin_id=" + id('__kf_e2e_tr_revoked_trainee__'));
        check('trainee: AI Order Training follows the Order58 session, not the local table (revocation waits for the session to end — documented)', (await go(s.p, '/agent/ai-training')).path === '/agent/ai-training');
        await s.ctx.close();
        s = await signIn(browser, '__kf_e2e_tr_revoked_operation__');
        sql("UPDATE order58_agents SET status='disable' WHERE admin_id=" + id('__kf_e2e_tr_revoked_operation__'));
        const imports = sql('SELECT COUNT(*) FROM order_testing_demo_orders');
        const x = await postFrom(s.p, '/order-testing/sync-demo-orders', {});
        check('operation: the original Order Testing gate still revokes — the POST executes nothing, the next page asks for sign-in', x.path === '/login' && sql('SELECT COUNT(*) FROM order_testing_demo_orders') === imports && (await go(s.p, '/order-testing')).path === '/login', x.path);
        await s.ctx.close();
    }

    console.log('6. Trainee → agent on the same Order58 account:');
    {
        let s = await signIn(browser, '__kf_e2e_tr_promoted__');
        const traineeEra = await startTraining(s.p);
        sql("UPDATE ai_training_attempts SET call_started_at=UTC_TIMESTAMP(), call_status='ENDED' WHERE public_id='" + traineeEra + "'");
        fx.mock.users.__kf_e2e_tr_promoted__.user_type = 'agent';
        writeMockUsers();
        await go(s.p, '/agent/ai-training');
        check('the open session keeps the role Order58 gave at sign-in until it ends (documented)', (await sidebar(s.p)).role === 'Trainee');
        await Promise.all([s.p.waitForNavigation({ waitUntil: 'networkidle0' }), s.p.click('.sidebar__logout button')]);
        await s.ctx.close();
        s = await signIn(browser, '__kf_e2e_tr_promoted__');
        sb = await sidebar(s.p);
        check('signing in again, Order58 now says agent: the agent sidebar', pathOf(s.p) === '/agent' && sb.role === 'Agent' && sb.items.split('|').length === 6, pathOf(s.p) + ' ' + sb.items);
        await go(s.p, '/agent/ai-training/order/original/' + S + '/' + O + '/results');
        const theirs = await s.p.evaluate(() => [...document.querySelectorAll('a[href*="/attempt/"]')].map((a) => a.getAttribute('href')).join(' '));
        check('their trainee-era attempt is still listed as theirs', theirs.includes(traineeEra));
        const P = id('__kf_e2e_tr_promoted__');
        L = await listing(s.p, '/agent/ai-training');
        check('the Score column: — while their only attempt is unfinished', L.heads === PANEL_HEADS && L.score === '—', L.score);
        addAttempt('TRAINEE', P, 'COMPLETED', 42.5, 1);
        L = await listing(s.p, '/agent/ai-training');
        check('…a trainee-era score is still theirs after becoming an agent', L.score === '42.5%', L.score);
        addAttempt('AGENT', P, 'COMPLETED', 88, 2);
        L = await listing(s.p, '/agent/ai-training');
        check('…and a later agent-era score replaces it', L.score === '88%', L.score);
        await go(s.p, '/agent/ai-training/order/original/' + S + '/' + O + '/results');
        const madeAs = await s.p.$$eval('[data-tr-role]', (x) => [...new Set(x.map((e) => e.textContent.trim()))].sort().join('|'));
        check('…and their attempts say which role each was made in', madeAs === 'as Agent|as Trainee', madeAs);
        L = await listing(agent.p, '/agent/ai-training');
        check('…while another agent still sees —', L.score === '—', L.score);
        dropAdded();
        check('…and still opens, receipt page included', (await go(s.p, '/agent/ai-training/attempt/' + traineeEra + '/result')).status === 200 && (await go(s.p, '/agent/ai-training/attempt/' + traineeEra + '/receipt')).status === 200 && (await go(s.p, '/agent/ai-training/session/' + traineeEra)).status === 200);
        check('…and is still recorded as TRAINEE', sql("SELECT actor_type FROM ai_training_attempts WHERE public_id='" + traineeEra + "'") === 'TRAINEE');
        check('another agent still cannot open it', (await go(agent.p, '/agent/ai-training/attempt/' + traineeEra + '/result')).status === 404);
        check('the promoted login is recorded as AGENT on the same row', (activity('__kf_e2e_tr_promoted__') || {}).type === 'AGENT' && activity('__kf_e2e_tr_promoted__').count === 2);
        await s.ctx.close();
    }

    console.log('7. Administrator, agent and operation areas — unchanged:');
    sb = await sidebar(await (async () => { await go(agent.p, '/agent'); return agent.p; })());
    check('agent: Store Chat with the full 6-entry Agent sidebar (Testing Results included)', pathOf(agent.p) === '/agent' && sb.items === 'Store Chat|Rule Chat|Rule list|Practice Orders|AI Order Training|Testing Results' && sb.role === 'Agent' && sb.brand === 'Agent Panel', sb.items);
    check('agent: Practice Orders and the Rule list still open; Manage Orders still refused', (await go(agent.p, '/agent/practice-orders')).path === '/agent/practice-orders' && (await go(agent.p, '/agent/rule-chat/rules')).path === '/agent/rule-chat/rules' && (await go(agent.p, '/order-testing')).path === '/agent');
    await agent.ctx.close();
    {
        const op = await signIn(browser, '__kf_e2e_tr_operation__');
        const traineeAttempt = sql("SELECT public_id FROM ai_training_attempts WHERE actor_type='TRAINEE' AND status='COMPLETED' AND actor_id=" + id('__kf_e2e_tr_trainee__') + ' LIMIT 1');
        check('operation: the trainee\'s comparison and receipt open on the staff mount', (await go(op.p, '/ai-training/attempt/' + traineeAttempt + '/result')).status === 200 && !!(await op.p.$('.ot-books')) && (await go(op.p, '/ai-training/attempt/' + traineeAttempt + '/receipt')).status === 200 && !!(await op.p.$('.rc-pair')));
        L = await listing(op.p, '/ai-training');
        check('operation listing: no Order Date and no Score column; month and day under the number', L.heads === STAFF_HEADS && L.date === DAY && L.score === null, L.heads + ' / ' + L.number);
        check('operation: Manage Orders and staff AI Order Training open; the agent area is refused', (await go(op.p, '/order-testing')).status === 200 && (await go(op.p, '/ai-training')).path === '/ai-training' && (await go(op.p, '/agent')).path === '/order-testing' && (await go(op.p, '/agent/ai-training')).path === '/order-testing');
        await op.ctx.close();
        const admin = await signIn(browser, fx.admin, fx.adminPassword);
        check('administrator lands on the dashboard', pathOf(admin.p) === '/');
        L = await listing(admin.p, '/ai-training');
        check('administrator listing: no Order Date and no Score column; month and day under the number', L.heads === STAFF_HEADS && L.date === DAY && L.score === null, L.heads + ' / ' + L.number);
        await go(admin.p, '/ai-training/order/original/' + S + '/' + O + '/results');
        const rows = await admin.p.evaluate(() => [...document.querySelectorAll('table tbody tr')].map((tr) => [...tr.querySelectorAll('td')].map((td) => td.innerText.trim())));
        check('staff results label each person by their realm: Trainee and Agent', rows.some((c) => c[1] === 'E2E Trainee' && c[2] === 'Trainee') && rows.some((c) => c[1] === 'E2E Agent' && c[2] === 'Agent'), JSON.stringify(rows.map((c) => c.slice(1, 3))));
        await go(admin.p, '/order-testing/store/' + S + '/order/' + O + '/demo-orders/all');
        check('staff demo orders name the practitioner "Trainee <username>"', (await text(admin.p)).includes('Trainee __kf_e2e_tr_trainee__'));
        const done2 = sql("SELECT public_id FROM ai_training_attempts WHERE actor_type='TRAINEE' AND status='COMPLETED' AND actor_id=" + id('__kf_e2e_tr_trainee__') + ' LIMIT 1');
        check('administrator: the comparison and receipt open on the staff mount, links inside AI Order Training', (await go(admin.p, '/ai-training/attempt/' + done2 + '/result')).status === 200 && (await admin.p.$eval('a[href$="/receipt"]', (a) => a.getAttribute('href'))).endsWith('/ai-training/attempt/' + done2 + '/receipt') && (await go(admin.p, '/ai-training/attempt/' + done2 + '/receipt')).status === 200 && !!(await admin.p.$('.rc-pair')));
        check('administrator: the Manage Orders comparison and receipt of the same Practice Order still open as before', (await go(admin.p, '/order-testing/store/' + S + '/order/' + O + '/demo/' + fx.demoId)).status === 200 && !!(await admin.p.$('.ot-books')) && (await admin.p.$eval('a[href$="/receipt"]', (a) => a.getAttribute('href'))).includes('/order-testing/') && (await go(admin.p, '/order-testing/store/' + S + '/order/' + O + '/demo/' + fx.demoId + '/receipt')).status === 200);
        await Promise.all([admin.p.waitForNavigation({ waitUntil: 'networkidle0' }), admin.p.click('.sidebar__logout button')]);
        check('administrator sign-out still works', pathOf(admin.p) === '/login');
        await admin.ctx.close();
    }

    await browser.close();
    console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
    process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
