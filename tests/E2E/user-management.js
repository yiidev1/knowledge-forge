/*
 * User Management and "Login as User" (administrator impersonation) in real Chrome, against the local Order58
 * stand-in. Test database only; no OpenAI call, no real Order58 request, nothing paid.
 *
 * Runs on the trainee fixture AFTER ai-training-trainee.js (it reuses the completed trainee attempt, the
 * agent's open attempt and the promoted user's trainee-era attempt that run leaves behind):
 *
 *   KF_FIXTURES=/tmp/kf-trainee.json KF_MOCK_USERS=/tmp/kf-trainee-users.json KF_DEMO_DIR=/tmp/kf-trainee-demo
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-trainee.php > "$KF_FIXTURES"
 *   (start the stand-in and the server exactly as ai-training-trainee.js describes)
 *   (cd tests/E2E && KF_FIXTURES=... KF_MOCK_USERS=... KF_DEMO_DIR=... node ai-training-trainee.js)
 *   (cd tests/E2E && KF_FIXTURES=... KF_MOCK_USERS=... node user-management.js)
 *   # the time limit, with the server restarted with AUTH_IMPERSONATION_MAX_MINUTES=1:
 *   (cd tests/E2E && KF_UM_EXPIRY=1 KF_FIXTURES=... KF_MOCK_USERS=... node user-management.js)
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training-trainee.php --cleanup
 *
 * KF_SHOTS=<dir> saves screenshots of the pages it checks.
 */
const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const USERS_FILE = process.env.KF_MOCK_USERS;
const SHOTS = process.env.KF_SHOTS || '';
const DB = process.env.KF_TEST_DB || 'knowledge_forge_test';
const LOG = path.join(__dirname, '..', '..', 'runtime', 'logs', 'app.log');
const PW = fx.mock.password;
const U = fx.mock.users;
const S = fx.store;
const O = fx.order;
const MERCHANT = { admin_id: 987655987, username: '__kf_e2e_um_merchant__', user_type: 'merchant', status: 'active' };

const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const sql = (q) => execFileSync('mysql', [DB, '-N', '-e', q]).toString().trim();
const id = (u) => U[u].admin_id;
let failures = 0;
const check = (name, ok, detail) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + detail + ']')); if (!ok) failures++; };
const pathOf = (p) => new URL(p.url()).pathname;
const shot = async (p, name) => { if (SHOTS) { await p.evaluate(() => document.fonts.ready); await p.screenshot({ path: path.join(SHOTS, name + '.png'), fullPage: true }); } };

// Order58's view of the accounts: the fixture users, the promoted user now an agent, and a merchant (a type
// that may never be acted as) that the local directory does not hold.
fx.mock.users.__kf_e2e_tr_promoted__.user_type = 'agent';
fx.mock.extra_accounts = (fx.mock.extra_accounts || []).concat([MERCHANT]);
fs.writeFileSync(USERS_FILE, JSON.stringify(fx.mock));

async function signIn(browser, username, password = PW) {
    const ctx = await browser.createBrowserContext();
    const p = await ctx.newPage();
    await p.setViewport({ width: 1600, height: 1000 });
    p.on('dialog', (d) => d.accept());
    await p.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await p.type('input[name="username"]', username);
    await p.type('input[name="password"]', password);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form button[type="submit"]')]);
    return { ctx, p };
}
async function go(p, url) { const r = await p.goto(BASE + url, { waitUntil: 'networkidle0' }); return { path: pathOf(p), status: r ? r.status() : 0 }; }
const text = (p) => p.evaluate(() => document.body.innerText);
const alerts = (p) => p.evaluate(() => [...document.querySelectorAll('.alert')].map((a) => a.innerText.trim()).join(' | '));
const sidebar = (p) => p.evaluate(() => ({
    items: [...document.querySelectorAll('.sidebar__nav .sidebar__link span:last-child')].map((e) => e.textContent.trim()).join('|'),
    brand: (document.querySelector('.sidebar__brand span:last-child') || {}).textContent,
    role: (document.querySelector('.sidebar__user-role') || {}).textContent,
    name: (document.querySelector('.sidebar__user-name') || {}).textContent,
}));
const banner = (p) => p.evaluate(() => {
    const b = document.querySelector('[data-um-banner]');
    const st = b ? b.querySelector('[data-um-banner-status]') : null;
    return b ? { text: b.innerText.replace(/\s+/g, ' ').trim(), user: b.querySelector('[data-um-banner-user]').textContent, role: b.querySelector('[data-um-banner-role]').textContent, status: st ? st.textContent : '', ret: !!b.querySelector('[data-um-return]') } : null;
});
const rows = (p) => p.evaluate(() => [...document.querySelectorAll('tr[data-um-user]')].map((tr) => {
    const c = [...tr.querySelectorAll('td')].map((td) => td.innerText.trim());
    const btn = tr.querySelector('[data-um-impersonate]');
    return { id: tr.getAttribute('data-um-user'), username: c[0], name: c[1], type: c[2], status: c[3], first: c[4], last: c[5], action: c[6], button: !!btn && !btn.disabled };
}));
const summary = (p) => p.evaluate(() => (document.querySelector('.um-list__summary') || {}).innerText || '');
// A POST from the page, as a real form submission (so the next page and its flash are what the user sees).
const submitPost = async (p, url, fields = {}) => {
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.evaluate((url, fields) => {
        const f = document.createElement('form');
        f.method = 'post';
        f.action = url;
        const c = document.querySelector('input[name="_csrf"]');
        Object.entries(Object.assign({ _csrf: c ? c.value : '' }, fields)).forEach(([k, v]) => { const i = document.createElement('input'); i.type = 'hidden'; i.name = k; i.value = v; f.appendChild(i); });
        document.body.appendChild(f);
        f.submit();
    }, url, fields)]);
    return { path: pathOf(p), alert: await alerts(p) };
};
const rawPost = (p, url, withToken) => p.evaluate(async (url, withToken) => {
    const c = document.querySelector('input[name="_csrf"]');
    const body = new URLSearchParams(withToken && c ? { _csrf: c.value } : {});
    const r = await fetch(url, { method: 'POST', body, credentials: 'same-origin', redirect: 'manual' });
    return r.type === 'opaqueredirect' ? 'redirect' : r.status;
}, url, withToken);
async function impersonate(p, username, query = '') {
    await p.bringToFront(); // a background tab in headless Chrome does not run its click handlers
    await go(p, '/admin/users?q=' + encodeURIComponent(username) + query);
    const btn = await p.$('button[data-um-impersonate][data-um-username="' + username + '"]');
    if (!btn) return { ok: false, path: pathOf(p) };
    await btn.click();
    await p.waitForSelector('dialog[data-um-dialog][open]');
    const dialog = await p.evaluate(() => ({ user: document.querySelector('[data-um-confirm-username]').textContent, role: document.querySelector('[data-um-confirm-role]').textContent, status: document.querySelector('[data-um-confirm-status]').textContent }));
    if (username === '__kf_e2e_tr_trainee__') await shot(p, 'um-confirm-dialog');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-um-confirm]')]);
    return { ok: true, dialog, path: pathOf(p) };
}
const returnToAdmin = async (p) => {
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('[data-um-return]')]);
    return { path: pathOf(p), search: new URL(p.url()).search, alert: await alerts(p) };
};
const activitySnapshot = () => sql('SELECT agent_admin_id, user_type, login_count, first_login_at, last_login_at FROM agent_login_activity WHERE agent_admin_id BETWEEN 987655960 AND 987655990 ORDER BY 1');
const adminLastLogin = () => sql("SELECT IFNULL(last_login_at,'') FROM admin_users WHERE username='" + fx.admin + "'");
const NEW_TRAINEE = { admin_id: 987655988, username: '__kf_e2e_um_new_trainee__', user_type: 'trainee', status: 'active' };
const logSize = () => (fs.existsSync(LOG) ? fs.statSync(LOG).size : 0);
const adminRowId = () => sql("SELECT id FROM admin_users WHERE username='" + fx.admin + "'");
const lastSession = () => sql('SELECT CONCAT_WS(\'|\', id, target_username, target_user_type, target_status, IFNULL(end_reason, \'open\')) FROM impersonation_sessions WHERE admin_user_id=' + adminRowId() + ' ORDER BY id DESC LIMIT 1');

async function syncSection(browser) {
    console.log('13. Sync Users — the existing Order58 agents sync, run immediately from User Management:');
    let r;
    const ad = await signIn(browser, fx.admin, fx.adminPassword);
    const q = '?q=__kf_e2e_&per_page=50';
    await go(ad.p, '/admin/users' + q);
    const btn = await ad.p.evaluate(() => {
        const b = document.querySelector('.page-header__actions [data-um-sync-button]');
        const h = document.querySelector('.page-header__title');
        return b ? { text: b.innerText.trim(), disabled: b.disabled, right: b.getBoundingClientRect().right > window.innerWidth / 2, sameRow: Math.abs(b.getBoundingClientRect().top - h.getBoundingClientRect().top) < 40, loader: !document.querySelector('[data-um-sync]').hidden } : null;
    });
    check('a Sync Users button, top right beside the heading, idle; no loader or queue message', btn && /Sync Users/.test(btn.text) && !btn.disabled && btn.right && btn.sameRow && !btn.loader && !(await text(ad.p)).includes('Queued'), JSON.stringify(btn));
    // Order58 gains a trainee the local directory has never seen; its agents list answers slowly so the
    // running state can be watched.
    fx.mock.extra_accounts = fx.mock.extra_accounts.concat([NEW_TRAINEE]);
    fx.mock.agents_list_delay_ms = 2500;
    fs.writeFileSync(USERS_FILE, JSON.stringify(fx.mock));
    const before = { activity: activitySnapshot(), imp: sql('SELECT COUNT(*), IFNULL(MAX(id),0) FROM impersonation_sessions') + '/' + sql('SELECT COUNT(*) FROM impersonation_events'), maxRun: +sql('SELECT IFNULL(MAX(id),0) FROM integration_sync_runs') };
    const otherAdmin = await signIn(browser, fx.admin, fx.adminPassword); // another browser, another session
    const other = otherAdmin.p;
    await go(other, '/admin/users');
    await ad.p.bringToFront();
    const landed = ad.p.waitForNavigation({ waitUntil: 'networkidle0', timeout: 30000 }).then(() => true, () => false);
    await ad.p.click('[data-um-sync-button]');
    await wait(700);
    const running = await ad.p.evaluate(() => ({ disabled: document.querySelector('[data-um-sync-button]').disabled, label: document.querySelector('[data-um-sync-label]').textContent.trim(), spinner: !document.querySelector('[data-um-sync-button] .um-spinner').hidden, loader: !document.querySelector('[data-um-sync]').hidden }));
    const runRow = sql('SELECT CONCAT_WS(\'|\', id, type, status) FROM integration_sync_runs WHERE id > ' + before.maxRun + ' ORDER BY id LIMIT 1');
    check('pressing it starts the sync at once: spinner, "Syncing Users…", button disabled; the run is RUNNING in this request (never queued)', running.disabled && running.label === 'Syncing Users…' && running.spinner && running.loader && /\|agents\|running$/.test(runRow) && sql("SELECT COUNT(*) FROM integration_sync_runs WHERE status='pending' AND id > " + before.maxRun) === '0', JSON.stringify(running) + ' ' + runRow);
    await shot(ad.p, 'um-sync-running');
    const clickAgain = await ad.p.evaluate(() => { document.querySelector('[data-um-sync-button]').click(); return true; });
    const concurrent = await other.evaluate(async () => {
        const f = new FormData(document.querySelector('[data-um-sync-form]'));
        const r = await fetch('/admin/users/sync', { method: 'POST', body: f, credentials: 'same-origin', headers: { Accept: 'application/json' } });
        return { status: r.status, body: await r.json() };
    });
    check('a second click does nothing, and a sync from another administrator\'s browser is refused while one runs (409, no second run)', clickAgain && concurrent.status === 409 && concurrent.body.busy === true && +sql('SELECT COUNT(*) FROM integration_sync_runs WHERE id > ' + before.maxRun) === 1, JSON.stringify(concurrent));
    await otherAdmin.ctx.close();
    const ok = await landed;
    const done = new URL(ad.p.url());
    const runId = done.searchParams.get('synced');
    const result = await ad.p.evaluate(() => { const a = document.querySelector('[data-um-sync-result]'); return a ? { kind: a.getAttribute('data-um-sync-result'), text: a.innerText.trim() } : null; });
    check('when it finishes the list reloads by itself — filters kept — with the counts; button idle again', ok && !!runId && done.searchParams.get('q') === '__kf_e2e_' && done.searchParams.get('per_page') === '50' && result && result.kind === 'ok' && /\d+ new, \d+ updated, \d+ unchanged, \d+ marked inactive/.test(result.text) && !(await ad.p.$eval('[data-um-sync-button]', (b) => b.disabled)), result && result.text);
    check('the run was executed by the request and finished (completed, no worker involved)', sql('SELECT CONCAT_WS(\'|\', type, status, requested_by_admin_id, started_at = created_at) FROM integration_sync_runs WHERE id=' + runId) === 'agents|completed|' + adminRowId() + '|1');
    await shot(ad.p, 'um-sync-done');
    const after = await rows(ad.p);
    await go(ad.p, '/admin/users?q=' + NEW_TRAINEE.username);
    const fresh = await rows(ad.p);
    const find = (u) => fresh.concat(after).find((x) => x.username === u) || {};
    check('the new Order58 trainee now appears (Trainee, Active, never signed in)', find(NEW_TRAINEE.username).type === 'Trainee' && find(NEW_TRAINEE.username).status === 'Active' && find(NEW_TRAINEE.username).last === '—', JSON.stringify(find(NEW_TRAINEE.username)));
    check('a changed role is shown (directory said disabled agent; Order58 says active trainee)', find('__kf_e2e_tr_mirror_conflict_role__').type === 'Trainee' && find('__kf_e2e_tr_mirror_conflict_role__').status === 'Active', JSON.stringify(find('__kf_e2e_tr_mirror_conflict_role__')));
    check('a changed status is shown (directory said disabled; Order58 says active — and the reverse)', find('__kf_e2e_tr_mirror_conflict_status__').status === 'Active' && find('__kf_e2e_tr_fb_mirror_says_active__').status === 'Disabled');
    check('agents, operation users and trainees all came through, no duplicates', ['Agent', 'Operation', 'Trainee'].every((t) => after.some((x) => x.type === t)) && sql("SELECT COUNT(*) - COUNT(DISTINCT admin_id) FROM order58_agents WHERE username LIKE '\\\\_\\\\_kf\\\\_e2e\\\\_%'") === '0');
    check('login history and the impersonation audit are untouched by the sync', activitySnapshot() === before.activity && sql('SELECT COUNT(*), IFNULL(MAX(id),0) FROM impersonation_sessions') + '/' + sql('SELECT COUNT(*) FROM impersonation_events') === before.imp);
    check('filters and pagination still work after it', (await go(ad.p, '/admin/users?q=__kf_e2e_&type=trainee')).status === 200 && (await rows(ad.p)).every((x) => x.type === 'Trainee'));
    delete fx.mock.agents_list_delay_ms;
    // A queued or scheduled agents sync is never overlapped.
    sql("INSERT INTO integration_sync_runs (type, status, attempts, progress_json, created_at, updated_at) VALUES ('agents', 'pending', 0, '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    const queuedId = sql("SELECT MAX(id) FROM integration_sync_runs WHERE type='agents' AND status='pending'");
    await go(ad.p, '/admin/users' + q);
    await ad.p.click('[data-um-sync-button]');
    await ad.p.waitForFunction(() => !document.querySelector('[data-um-sync-error]').hidden, { timeout: 15000 });
    const busyMsg = await ad.p.evaluate(() => ({ text: document.querySelector('[data-um-sync-error]').innerText, enabled: !document.querySelector('[data-um-sync-button]').disabled, label: document.querySelector('[data-um-sync-label]').textContent.trim() }));
    check('with an agents sync already queued (schedule / Sync Agents) it refuses, says so, and re-enables the button', /already queued or running/.test(busyMsg.text) && busyMsg.enabled && busyMsg.label === 'Sync Users' && sql('SELECT status FROM integration_sync_runs WHERE id=' + queuedId) === 'pending', JSON.stringify(busyMsg));
    sql('DELETE FROM integration_sync_runs WHERE id=' + queuedId);
    // A failing sync says so.
    fx.mock.agents_list_error = true;
    fs.writeFileSync(USERS_FILE, JSON.stringify(fx.mock));
    await go(ad.p, '/admin/users' + q);
    const maxBefore = +sql('SELECT IFNULL(MAX(id),0) FROM integration_sync_runs');
    await ad.p.click('[data-um-sync-button]');
    await ad.p.waitForFunction(() => !document.querySelector('[data-um-sync-error]').hidden, { timeout: 15000 });
    const failed = await ad.p.evaluate(() => ({ text: document.querySelector('[data-um-sync-error]').innerText, enabled: !document.querySelector('[data-um-sync-button]').disabled }));
    check('a failed sync shows a clear error, re-enables the button, keeps the list, and leaves nothing queued', /user sync failed/.test(failed.text) && failed.enabled && (await rows(ad.p)).length > 0 && sql('SELECT CONCAT_WS(\'|\', COUNT(*), MIN(status)) FROM integration_sync_runs WHERE id > ' + maxBefore) === '1|failed', failed.text);
    await shot(ad.p, 'um-sync-failed');
    delete fx.mock.agents_list_error;
    fs.writeFileSync(USERS_FILE, JSON.stringify(fx.mock));
    check('without the CSRF token it is refused', (await rawPost(ad.p, '/admin/users/sync', false)) === 422);
    check('Order58 Data Management\'s own Sync Agents is still there (queued, unchanged)', (await go(ad.p, '/admin/order58')).status === 200 && (await text(ad.p)).includes('Sync Agents'));
    r = await impersonate(ad.p, NEW_TRAINEE.username);
    const runsBefore = sql('SELECT COUNT(*) FROM integration_sync_runs');
    const impPost = await rawPost(ad.p, '/admin/users/sync', true);
    check('the newly synced trainee can be logged in as; an impersonated session cannot sync', r.ok && r.path === '/agent/ai-training' && impPost === 'redirect' && sql('SELECT COUNT(*) FROM integration_sync_runs') === runsBefore);
    r = await returnToAdmin(ad.p);
    check('…and Return to Admin', r.path === '/admin/users');
    await ad.ctx.close();
    for (const u of ['__kf_e2e_tr_agent__', '__kf_e2e_tr_operation__', '__kf_e2e_tr_trainee__']) {
        const s2 = await signIn(browser, u);
        const n = sql('SELECT COUNT(*) FROM integration_sync_runs');
        const x = await rawPost(s2.p, '/admin/users/sync', true);
        check(u.replace(/__kf_e2e_tr_|__/g, '') + ' cannot start a sync', x === 'redirect' && sql('SELECT COUNT(*) FROM integration_sync_runs') === n);
        await s2.ctx.close();
    }
}

async function expiryRun(browser) {
    console.log('Time limit (server started with AUTH_IMPERSONATION_MAX_MINUTES=1):');
    const admin = await signIn(browser, fx.admin, fx.adminPassword);
    const r = await impersonate(admin.p, '__kf_e2e_tr_agent__');
    check('impersonation starts', r.ok && r.path === '/agent' && !!(await banner(admin.p)), r.path);
    console.log('  … waiting 62 s for the 1-minute limit');
    await wait(62000);
    const after = await go(admin.p, '/agent');
    check('after the limit the next page ends the whole session and says so on the sign-in page', after.path === '/login' && /time limit/i.test(await alerts(admin.p)), after.path + ' ' + (await alerts(admin.p)));
    check('…the administrator is NOT restored', (await go(admin.p, '/admin/users')).path === '/login');
    check('…and the agent session is gone too', (await go(admin.p, '/agent/ai-training')).path === '/login');
    check('…Return to Admin restores nothing', (await rawPost(admin.p, '/impersonation/stop', true)) === 'redirect' && (await go(admin.p, '/admin/users')).path === '/login');
    const row = lastSession();
    check('…and the audit row is closed as expired, with its duration', /\|__kf_e2e_tr_agent__\|agent\|active\|expired$/.test(row) && +sql('SELECT duration_seconds FROM impersonation_sessions WHERE id=' + row.split('|')[0]) >= 60, row);
    await admin.ctx.close();
}

(async () => {
    const browser = await puppeteer.launch({ executablePath: '/usr/bin/google-chrome', headless: 'new', args: ['--no-sandbox', '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1'] });
    if (process.env.KF_UM_SYNC_ONLY) {
        await syncSection(browser);
        sql('DELETE FROM order58_agents WHERE username LIKE \'\\_\\_kf\\_e2e\\_um\\_%\'');
        await browser.close();
        console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
        process.exit(failures ? 1 : 0);
    }
    if (process.env.KF_UM_EXPIRY) {
        await expiryRun(browser);
        await browser.close();
        console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
        process.exit(failures ? 1 : 0);
    }

    // Thirty extra directory rows, so the listing has more than one page; removed at the end.
    sql('DELETE FROM order58_agents WHERE username LIKE \'\\_\\_kf\\_e2e\\_um\\_%\'');
    const bulk = [];
    for (let i = 0; i < 30; i++) bulk.push("(" + (987655700 + i) + ", '__kf_e2e_um_bulk_" + String(i).padStart(2, '0') + "__', 'Bulk', 'User " + i + "', 'inactive', 'agent', REPEAT('0',64), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    sql('INSERT INTO order58_agents (admin_id, username, first_name, last_name, status, user_type, sync_hash, synced_at, created_at, updated_at) VALUES ' + bulk.join(','));
    const activityBefore = activitySnapshot();
    let adminLoginBefore = '';
    const logFrom = logSize();

    console.log('1. Administrator — the User Management page:');
    const admin = await signIn(browser, fx.admin, fx.adminPassword);
    let p = admin.p;
    let sb = await sidebar(p);
    check('the administrator sidebar has User Management', sb.items.split('|').includes('User Management'), sb.items);
    let r = await go(p, '/admin/users');
    check('the page opens for an administrator', r.status === 200 && r.path === '/admin/users' && (await p.$eval('h1', (h) => h.textContent.trim())) === 'User Management');
    const heads = await p.evaluate(() => [...document.querySelectorAll('.um-table thead th')].map((t) => t.textContent.trim()).join('|'));
    check('columns: username, name, type, status, first/last login, action (no Order58 User ID, no Login Count)', heads === 'Username|Full Name|User Type|Account Status|First Login|Last Login|Action', heads);
    check('the Login status filter is gone; Search, User type, Account status and Per page remain', !(await p.$('#um-filter-login')) && !!(await p.$('#um-filter-q')) && !!(await p.$('#um-filter-type')) && !!(await p.$('#um-filter-status')) && !!(await p.$('#um-filter-size')));
    await go(p, '/admin/users?q=__kf_e2e_tr_');
    let list = await rows(p);
    const mirrorCount = sql("SELECT COUNT(*) FROM order58_agents WHERE username LIKE '\\_\\_kf\\_e2e\\_tr\\_%' AND user_type IN ('agent','operation','trainee')");
    check('search lists every fixture account the directory holds — every type and status', String(list.length) === mirrorCount && ['Agent', 'Operation', 'Trainee'].every((t) => list.some((x) => x.type === t)) && ['Active', 'Inactive', 'Disabled'].every((s) => list.some((x) => x.status === s)), list.length + ' vs ' + mirrorCount);
    check('…the total is shown', (await summary(p)).includes('of ' + mirrorCount + ' user'), await summary(p));
    const never = list.find((x) => x.username === '__kf_e2e_tr_trainee_disabled__');
    check('a user who never signed in: no dates', never && never.first === '—' && never.last === '—', JSON.stringify(never));
    const seen = list.find((x) => x.username === '__kf_e2e_tr_trainee__');
    check('a user who signed in: their dates (application timezone)', seen && / (EST|EDT)$/.test(seen.first) && / (EST|EDT)$/.test(seen.last), JSON.stringify(seen));
    check('every row — active, inactive and disabled — has an enabled Login as User button; no "Not available"', list.length > 0 && list.every((x) => x.button && x.action === 'Login as User') && !(await text(p)).includes('Not available'));
    const widths = await p.$$eval('[data-um-impersonate]', (bs) => [...new Set(bs.map((b) => Math.round(b.getBoundingClientRect().width)))]);
    const overflow = await p.$eval('.um-table-wrap', (w) => w.scrollWidth - w.clientWidth);
    check('the buttons share one width and the table needs no horizontal scroll at 1600 px', widths.length === 1 && overflow <= 0, widths.join(',') + ' / overflow ' + overflow);
    await shot(p, 'um-listing');
    for (const [q, test, label] of [
        ['&type=trainee', (x) => x.type === 'Trainee', 'type Trainee'],
        ['&type=operation', (x) => x.type === 'Operation', 'type Operation'],
        ['&status=disabled', (x) => x.status === 'Disabled', 'status Disabled'],
        ['&status=inactive', (x) => x.status === 'Inactive', 'status Inactive'],
    ]) {
        await go(p, '/admin/users?q=__kf_e2e_tr_' + q);
        const got = await rows(p);
        check('filter ' + label + ' narrows the list', got.length > 0 && got.every(test) && got.length < list.length, got.length + ' rows');
    }
    await go(p, '/admin/users?q=' + id('__kf_e2e_tr_operation__'));
    list = await rows(p);
    check('search by Order58 User ID finds that one user', list.length === 1 && list[0].username === '__kf_e2e_tr_operation__', JSON.stringify(list.map((x) => x.username)));
    await go(p, '/admin/users?q=' + encodeURIComponent('E2E Operation'));
    list = await rows(p);
    check('search by display name', list.length > 0 && list.every((x) => x.name === 'E2E Operation'), list.length);
    await go(p, '/admin/users?q=__kf_e2e_um_bulk');
    list = await rows(p);
    const pager = await p.$$eval('.pagination a, .pager a, nav a[href*="page="]', (as) => as.map((a) => a.getAttribute('href')));
    check('pagination: 30 matches, 25 on page one, a link to page two', list.length === 25 && (await summary(p)).includes('of 30 users') && pager.some((h) => h.includes('page=2')), list.length + ' / ' + pager.join(','));
    await go(p, '/admin/users?q=__kf_e2e_um_bulk&page=2');
    const page2 = await rows(p);
    check('…page two holds the other 5', page2.length === 5 && !page2.some((x) => list.some((y) => y.id === x.id)), page2.length);
    await go(p, '/admin/users?q=__kf_e2e_um_bulk&per_page=50');
    check('…per page 50 shows all 30', (await rows(p)).length === 30);
    await go(p, '/admin/users?q=__kf_e2e_um_bulk&type=x&status=y&login=z&per_page=7&page=-2');
    check('malformed filters are ignored, not an error', (await rows(p)).length === 25);
    await go(p, '/admin/users?q=' + encodeURIComponent('%'));
    check('a LIKE wildcard in the search is literal', (await rows(p)).length === 0);

    console.log('2. Login as a Trainee:');
    const second = await signIn(browser, fx.admin, fx.adminPassword); // another browser: must stay an administrator throughout
    adminLoginBefore = adminLastLogin(); // after the test's own (genuine) administrator sign-ins
    const staleTab = await admin.ctx.newPage();
    await staleTab.setViewport({ width: 1600, height: 1000 });
    await go(staleTab, '/admin/users?q=__kf_e2e_tr_agent__');
    r = await impersonate(p, '__kf_e2e_tr_trainee__', '&type=trainee');
    check('the confirmation names the user and role', r.dialog && r.dialog.user === '__kf_e2e_tr_trainee__' && r.dialog.role === 'Trainee', JSON.stringify(r.dialog));
    check('lands on AI Order Training', r.path === '/agent/ai-training', r.path);
    let b = await banner(p);
    check('the banner: Impersonation Mode — logged in as the trainee (Trainee), with Return to Admin', b && /Impersonation Mode — You are currently logged in as __kf_e2e_tr_trainee__ \(Trainee\)/.test(b.text) && b.ret, b && b.text);
    sb = await sidebar(p);
    check('the Trainee Panel: only AI Order Training and My Training Results', sb.brand === 'Trainee Panel' && sb.items === 'AI Order Training|My Training Results' && sb.role === 'Trainee' && sb.name === 'E2E Trainee', JSON.stringify(sb));
    await shot(p, 'um-trainee-panel');
    const traineeDone = sql("SELECT public_id FROM ai_training_attempts WHERE actor_type='TRAINEE' AND status='COMPLETED' AND actor_id=" + id('__kf_e2e_tr_trainee__') + ' ORDER BY id LIMIT 1');
    const agentOpen = sql("SELECT public_id FROM ai_training_attempts WHERE actor_type='AGENT' AND actor_id=" + id('__kf_e2e_tr_agent__') + ' ORDER BY id LIMIT 1');
    check('their own result, comparison and receipt open — banner on each', (await go(p, '/agent/ai-training/attempt/' + traineeDone + '/result')).status === 200 && !!(await p.$('.ot-books')) && !!(await banner(p)) && (await go(p, '/agent/ai-training/attempt/' + traineeDone + '/receipt')).status === 200 && !!(await p.$('.rc-pair')) && !!(await banner(p)));
    await shot(p, 'um-trainee-result');
    check('their results list shows their attempt, not the agent\'s', (await go(p, '/agent/ai-training/order/original/' + S + '/' + O + '/results')).status === 200 && (await p.content()).includes(traineeDone) && !(await p.content()).includes(agentOpen));
    check('another user\'s attempt is a 404', (await go(p, '/agent/ai-training/attempt/' + agentOpen + '/result')).status === 404);
    const refusedT = ['/agent', '/agent/practice-orders', '/agent/rule-chat', '/order-testing', '/practice-orders', '/ai-training', '/admin/users', '/', '/admin/order58/stores'];
    const leaksT = [];
    for (const u of refusedT) { const x = await go(p, u); if (x.path !== '/agent/ai-training') leaksT.push(u + '→' + x.path); }
    check('agent, operation and administrator pages are all refused', leaksT.length === 0, leaksT.join(', ') || refusedT.length + ' refused');
    await go(p, '/agent/ai-training?store=' + S);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form[action$="/' + O + '/train"] button')]);
    const assisted = (pathOf(p).match(/session\/([0-9a-f]{32})$/) || [])[1];
    check('an action is attributed to the effective user (TRAINEE, their id) — never the administrator', !!assisted && sql("SELECT CONCAT(actor_type,'|',actor_id) FROM ai_training_attempts WHERE public_id='" + assisted + "'") === 'TRAINEE|' + id('__kf_e2e_tr_trainee__'), assisted);
    check('the session page carries the banner too', !!(await banner(p)));

    console.log('3. Security while impersonating:');
    const nested = await submitPost(p, '/admin/users/' + id('__kf_e2e_tr_agent__') + '/impersonate');
    b = await banner(p);
    check('nested impersonation is refused: still the trainee, no administrator', nested.path === '/agent/ai-training' && b && b.user === '__kf_e2e_tr_trainee__', nested.path);
    await staleTab.bringToFront();
    const staleBtn = await staleTab.$('button[data-um-impersonate][data-um-username="__kf_e2e_tr_agent__"]');
    await staleBtn.click();
    await staleTab.waitForSelector('dialog[data-um-dialog][open]');
    await Promise.all([staleTab.waitForNavigation({ waitUntil: 'networkidle0' }), staleTab.click('[data-um-confirm]')]);
    b = await banner(staleTab);
    check('an old administrator tab cannot act: its Login as User is refused and nothing switches', pathOf(staleTab) === '/agent/ai-training' && b && b.user === '__kf_e2e_tr_trainee__', pathOf(staleTab));
    check('…and reloading its administrator page does not open it', (await go(staleTab, '/admin/users')).path === '/agent/ai-training');
    await staleTab.close();
    await p.bringToFront();
    check('another browser\'s administrator session is unaffected (no banner, still admin)', (await go(second.p, '/admin/users')).status === 200 && !(await banner(second.p)) && (await sidebar(second.p)).role === 'Administrator');
    check('Return to Admin without the CSRF token is refused and changes nothing', (await rawPost(p, '/impersonation/stop', false)) === 422 && (await go(p, '/agent/ai-training')).path === '/agent/ai-training' && !!(await banner(p)));
    r = await returnToAdmin(p);
    check('Return to Admin: back on User Management with the filters kept', r.path === '/admin/users' && r.search.includes('type=trainee') && r.search.includes('q=__kf_e2e_tr_trainee__') && /back in your administrator account/.test(r.alert), r.path + r.search);
    await shot(p, 'um-returned');
    sb = await sidebar(p);
    check('…the administrator sidebar and permissions are back; no banner', sb.items.includes('User Management') && sb.role === 'Administrator' && !(await banner(p)) && (await go(p, '/')).status === 200);
    check('…the trainee session is gone', (await go(p, '/agent/ai-training')).path === '/');
    check('…and Return to Admin again restores nothing more', (await rawPost(p, '/impersonation/stop', true)) === 'redirect' && (await go(p, '/admin/users')).status === 200);

    console.log('4. Login as an Agent:');
    r = await impersonate(p, '__kf_e2e_tr_agent__');
    check('lands on Store Chat (the Agent Panel)', r.ok && r.path === '/agent', r.path);
    sb = await sidebar(p);
    check('the full Agent sidebar', sb.brand === 'Agent Panel' && sb.items === 'Store Chat|Rule Chat|Rule list|Practice Orders|AI Order Training|Testing Results' && sb.role === 'Agent', sb.items);
    b = await banner(p);
    check('the banner names the agent (Agent)', b && b.user === '__kf_e2e_tr_agent__' && b.role === 'Agent', b && b.text);
    await shot(p, 'um-agent-panel');
    const agentPages = ['/agent', '/agent/rule-chat', '/agent/rule-chat/rules', '/agent/practice-orders', '/agent/ai-training'];
    const badA = [];
    for (const u of agentPages) { const x = await go(p, u); if (x.status !== 200 || x.path !== u || !(await banner(p))) badA.push(u + '→' + x.path + ' ' + x.status); }
    check('Store Chat, Rule Chat, Rule list, Practice Orders, AI Order Training all open, banner on each', badA.length === 0, badA.join(', ') || 'all 5');
    check('their own training only: the agent\'s attempt opens, the trainee\'s is a 404', (await go(p, '/agent/ai-training/session/' + agentOpen)).status === 200 && (await go(p, '/agent/ai-training/attempt/' + traineeDone + '/result')).status === 404);
    const refusedA = [['/admin/users', '/agent'], ['/', '/agent'], ['/order-testing', '/agent'], ['/admin/order58/stores', '/agent']];
    const leaksA = [];
    for (const [u, to] of refusedA) { const x = await go(p, u); if (x.path !== to) leaksA.push(u + '→' + x.path); }
    check('administrator and operation pages are refused', leaksA.length === 0, leaksA.join(', ') || 'refused');
    r = await returnToAdmin(p);
    check('Return to Admin', r.path === '/admin/users' && (await sidebar(p)).role === 'Administrator');

    console.log('5. Login as an Operation user:');
    r = await impersonate(p, '__kf_e2e_tr_operation__');
    check('lands on Manage Orders', r.ok && r.path === '/order-testing', r.path);
    sb = await sidebar(p);
    check('the operation sidebar: Manage Orders, Practice Orders, AI Order Training, Topic Management', sb.items === 'Manage Orders|Practice Orders|AI Order Training|Topic Management', sb.items);
    b = await banner(p);
    check('the banner names the operation user (Operation)', b && b.user === '__kf_e2e_tr_operation__' && b.role === 'Operation', b && b.text);
    await shot(p, 'um-operation-panel');
    const opLinks = await p.$$eval('.sidebar__nav a', (as) => as.map((a) => new URL(a.href).pathname));
    const badO = [];
    for (const u of opLinks) { const x = await go(p, u); if (x.status !== 200 || x.path !== u || !(await banner(p))) badO.push(u + '→' + x.path + ' ' + x.status); }
    check('every operation page opens, banner on each', badO.length === 0, badO.join(', ') || opLinks.join(' '));
    check('the trainee\'s comparison opens on the staff mount', (await go(p, '/ai-training/attempt/' + traineeDone + '/result')).path === '/ai-training/attempt/' + traineeDone + '/result' && !!(await p.$('.ot-books')));
    const refusedO = ['/admin/users', '/', '/admin/order58/stores', '/admin/order58/call-recordings', '/agent', '/agent/ai-training'];
    const leaksO = [];
    for (const u of refusedO) { const x = await go(p, u); if (x.path !== '/order-testing') leaksO.push(u + '→' + x.path); }
    check('administrator and agent pages are refused', leaksO.length === 0, leaksO.join(', ') || 'refused');
    r = await returnToAdmin(p);
    check('Return to Admin', r.path === '/admin/users' && (await sidebar(p)).role === 'Administrator');

    console.log('6. Trainee → agent history, as the promoted user:');
    r = await impersonate(p, '__kf_e2e_tr_promoted__');
    check('Order58 now says agent: the Agent Panel', r.ok && r.path === '/agent' && (await sidebar(p)).brand === 'Agent Panel', r.path);
    const traineeEra = sql("SELECT public_id FROM ai_training_attempts WHERE actor_type='TRAINEE' AND actor_id=" + id('__kf_e2e_tr_promoted__') + ' ORDER BY id LIMIT 1');
    await go(p, '/agent/ai-training/order/original/' + S + '/' + O + '/results');
    check('their trainee-era attempt is still theirs', !!traineeEra && (await p.content()).includes(traineeEra) && (await go(p, '/agent/ai-training/session/' + traineeEra)).status === 200, traineeEra);
    r = await returnToAdmin(p);
    check('Return to Admin', r.path === '/admin/users');

    console.log('7. Who may be impersonated — Order58 decides, at that moment:');
    const refusals = [
        ['an id Order58 does not know', 987655999, /no user with that ID/],
        ['id 0', 0, /not a valid/],
        ['a merchant (a type that may not sign in)', MERCHANT.admin_id, /Only agents, operation users and trainees/],
        ['Order58 cannot be asked', id('__kf_e2e_tr_fb_identity_down__'), /could not confirm/],
    ];
    for (const [label, target, msg] of refusals) {
        await go(p, '/admin/users');
        const x = await submitPost(p, '/admin/users/' + target + '/impersonate', { return: 'q=keep' });
        check('refused: ' + label + ' — still the administrator', x.path === '/admin/users' && msg.test(x.alert) && !(await banner(p)) && (await sidebar(p)).role === 'Administrator', x.path + ' ' + x.alert);
        if (target === id('__kf_e2e_tr_fb_identity_down__')) await shot(p, 'um-refused-order58-down');
    }

    console.log('7b. Inactive and disabled accounts may be acted as (Order58 still verifies identity and type):');
    for (const [u, home, status, pages] of [
        ['__kf_e2e_tr_agent_disabled__', '/agent', 'Disabled', ['/agent/practice-orders', '/agent/ai-training', '/agent/rule-chat']],
        ['__kf_e2e_tr_trainee_inactive__', '/agent/ai-training', 'Inactive', ['/agent/ai-training/order/original/' + S + '/' + O]],
        // (The fixture store has no knowledge base, so its Manage Orders store page redirects for everyone.)
        ['__kf_e2e_tr_operation_disabled__', '/order-testing', 'Disabled', ['/practice-orders', '/ai-training', '/ai-training/attempt/' + traineeDone + '/result']],
        ['__kf_e2e_tr_revoked_operation__', '/order-testing', 'Active', ['/practice-orders']],
        ['__kf_e2e_tr_fb_mirror_says_active__', '/agent', 'Disabled', ['/agent/practice-orders']],
    ]) {
        const x = await impersonate(p, u);
        b = await banner(p);
        const bad = [];
        for (const page of pages) { const g = await go(p, page); if (g.status !== 200 || g.path !== page || !(await banner(p))) bad.push(page + '→' + g.path + ' ' + g.status); }
        const short = u.replace(/__kf_e2e_tr_|__/g, '');
        check(short + ': lands on ' + home + ', the banner shows Order58\'s status "' + status + '", and its pages stay open (the gates do not end it)', x.ok && x.path === home && b && b.status === status && bad.length === 0, x.path + ' ' + (b && b.status) + ' ' + bad.join(', '));
        if (u === '__kf_e2e_tr_agent_disabled__') {
            check('…the confirmation showed the directory\'s status first', x.dialog.status === 'Disabled', x.dialog.status);
            await shot(p, 'um-disabled-agent-practice');
        }
        const row = lastSession();
        r = await returnToAdmin(p);
        check('…Return to Admin; the audit row records type and Order58 status', r.path === '/admin/users' && new RegExp('\\|' + u + '\\|').test(row), row);
    }
    for (const u of ['__kf_e2e_tr_agent_disabled__', '__kf_e2e_tr_trainee_inactive__', '__kf_e2e_tr_operation_disabled__']) {
        const s = await signIn(browser, u);
        check(u.replace(/__kf_e2e_tr_|__/g, '') + ' still cannot sign in with their own password', pathOf(s.p) === '/login' && (await text(s.p)).includes('Invalid username or password.'));
        await s.ctx.close();
    }

    console.log('7c. Rows created while impersonating are marked; the user\'s own are not:');
    // Re-runnable: an open attempt left by an earlier run would be resumed (keeping that run's stamp).
    sql("UPDATE ai_training_attempts SET status='CANCELLED' WHERE actor_id=" + id('__kf_e2e_tr_fb_trainee__') + " AND status IN ('OPEN','AWAITING')");
    sql("UPDATE order_testing_attempts SET status='EXPIRED' WHERE initiated_by_id=" + id('__kf_e2e_tr_fb_trainee__') + " AND status IN ('STARTED','MATCHED')");
    await p.bringToFront();
    r = await impersonate(p, '__kf_e2e_tr_fb_trainee__');
    const marked = lastSession().split('|')[0];
    await go(p, '/agent/ai-training?store=' + S);
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('form[action$="/' + O + '/train"] button')]);
    const assistedAttempt = (pathOf(p).match(/session\/([0-9a-f]{32})$/) || [])[1];
    const tab = new Promise((res) => browser.once('targetcreated', (t) => res(t)));
    await p.click('[data-session-practice]');
    const t = await Promise.race([tab, wait(6000)]);
    if (t) { const tp = await t.page(); if (tp) await tp.close(); }
    await wait(1200);
    await p.bringToFront();
    check('the training attempt carries the impersonation session (and still belongs to the trainee)', sql("SELECT CONCAT_WS('|', actor_type, actor_id, IFNULL(impersonation_session_id,'NULL')) FROM ai_training_attempts WHERE public_id='" + assistedAttempt + "'") === 'TRAINEE|' + id('__kf_e2e_tr_fb_trainee__') + '|' + marked, assistedAttempt);
    check('the Practice Order opened from it carries it too', sql("SELECT IFNULL(impersonation_session_id,'NULL') FROM order_testing_attempts WHERE initiated_by_type='TRAINEE' AND initiated_by_id=" + id('__kf_e2e_tr_fb_trainee__') + ' ORDER BY id DESC LIMIT 1') === marked);
    check('the trainee\'s own earlier attempts and Practice Orders stay unmarked', sql("SELECT COUNT(*) FROM ai_training_attempts WHERE actor_id=" + id('__kf_e2e_tr_trainee__') + " AND public_id='" + traineeDone + "' AND impersonation_session_id IS NULL") === '1' && sql('SELECT COUNT(*) FROM order_testing_attempts WHERE initiated_by_id=' + id('__kf_e2e_tr_trainee__') + ' AND impersonation_session_id IS NULL') !== '0');
    check('the audit events name the route and the ids it acted on', sql("SELECT COUNT(*) FROM impersonation_events WHERE session_id=" + marked + " AND event='action' AND route_name='agent.ai-training.order.train' AND JSON_UNQUOTE(JSON_EXTRACT(route_arguments, '$.orderId'))='" + O + "'") === '1' && sql("SELECT COUNT(*) FROM impersonation_events WHERE session_id=" + marked + " AND event='action' AND JSON_UNQUOTE(JSON_EXTRACT(route_arguments, '$.attemptId'))='" + assistedAttempt + "'") !== '0');
    r = await returnToAdmin(p);
    check('a non-numeric id is not a route', (await go(p, '/admin/users/abc/impersonate')).status === 404);
    check('Login as User without the CSRF token is refused', (await rawPost(p, '/admin/users/' + id('__kf_e2e_tr_agent__') + '/impersonate', false)) === 422 && !(await banner(p)));
    check('GET on the start address does nothing (POST only)', (await go(p, '/admin/users/' + id('__kf_e2e_tr_agent__') + '/impersonate')).status === 405 && !(await banner(p)) && (await go(p, '/admin/users')).status === 200);

    console.log('8. Sign out while impersonating:');
    r = await impersonate(p, '__kf_e2e_tr_trainee__');
    await Promise.all([p.waitForNavigation({ waitUntil: 'networkidle0' }), p.click('.sidebar__logout button')]);
    check('sign-out ends everything: the sign-in page', pathOf(p) === '/login');
    check('…no administrator', (await go(p, '/admin/users')).path === '/login');
    check('…no trainee', (await go(p, '/agent/ai-training')).path === '/login');
    check('…and no way back', (await rawPost(p, '/impersonation/stop', true)) === 'redirect' && (await go(p, '/admin/users')).path === '/login');
    await admin.ctx.close();
    await second.ctx.close();

    console.log('9. Sign-in history is untouched by impersonation:');
    check('agent_login_activity: no count, date or type changed for any impersonated user', activitySnapshot() === activityBefore);
    check('the administrator\'s own last login was not moved by Return to Admin', adminLastLogin() === adminLoginBefore, adminLoginBefore + ' → ' + adminLastLogin());

    console.log('10. Normal users cannot reach any of it:');
    for (const [u, home] of [['__kf_e2e_tr_agent__', '/agent'], ['__kf_e2e_tr_trainee__', '/agent/ai-training'], ['__kf_e2e_tr_operation__', '/order-testing']]) {
        const s = await signIn(browser, u);
        const who = (await sidebar(s.p)).name;
        const page = await go(s.p, '/admin/users');
        const start = await rawPost(s.p, '/admin/users/' + id('__kf_e2e_tr_agent__') + '/impersonate', true);
        const stop = await rawPost(s.p, '/impersonation/stop', true);
        const after = await go(s.p, home);
        check(u.replace(/__kf_e2e_tr_|__/g, '') + ': no menu entry, the page and both actions refused, still themselves', !(await sidebar(s.p)).items.includes('User Management') && page.path === home && start === 'redirect' && stop === 'redirect' && after.path === home && (await sidebar(s.p)).name === who && !(await banner(s.p)), page.path + ' ' + start + ' ' + stop);
        await s.ctx.close();
    }

    console.log('11. The audit trail — database:');
    const A = adminRowId();
    const sessions = sql('SELECT COUNT(*), SUM(ended_at IS NULL), GROUP_CONCAT(DISTINCT end_reason ORDER BY end_reason), GROUP_CONCAT(DISTINCT target_status ORDER BY target_status), GROUP_CONCAT(DISTINCT target_user_type ORDER BY target_user_type), MIN(duration_seconds >= 0) FROM impersonation_sessions WHERE admin_user_id=' + A).split('\t');
    check('one closed row per impersonation, every role, every status, with how it ended', +sessions[0] >= 11 && sessions[1] === '0' && /^(expired,)?returned,session_cleared$/.test(sessions[2]) && sessions[3] === 'active,disable,inactive' && sessions[4] === 'agent,operation,trainee' && sessions[5] === '1', sessions.join(' | '));
    const refusedRows = sql("SELECT GROUP_CONCAT(DISTINCT reason ORDER BY reason) FROM impersonation_events WHERE event='refused' AND admin_user_id=" + A);
    check('refused starts are recorded with their reason', refusedRows === 'already_impersonating,invalid_id,not_found,order58_unavailable,unsupported_type' || refusedRows === 'invalid_id,not_found,order58_unavailable,unsupported_type', refusedRows);
    check('every action row belongs to a session, with method, path, status and correlation id', sql("SELECT COUNT(*) FROM impersonation_events WHERE event='action' AND admin_user_id=" + A + ' AND (session_id IS NULL OR http_method IS NULL OR path IS NULL OR http_status IS NULL OR correlation_id IS NULL)') === '0' && +sql("SELECT COUNT(*) FROM impersonation_events WHERE event='action' AND admin_user_id=" + A) >= 3);

    console.log('12. The audit trail — application log (kept alongside):');
    const fd = fs.openSync(LOG, 'r');
    const size = logSize() - logFrom;
    const buf = Buffer.alloc(Math.max(0, size));
    fs.readSync(fd, buf, 0, size, logFrom);
    fs.closeSync(fd);
    const log = buf.toString('utf8');
    const count = (s) => log.split(s).length - 1;
    check('started, ended, refused and action lines are written', count('impersonation started') >= 11 && count('impersonation ended') >= 11 && count('impersonation refused') >= 4 && count('impersonation action') >= 1, ['started', 'ended', 'refused', 'action'].map((k) => k + '=' + count('impersonation ' + k)).join(' '));
    check('…naming both identities and the shared impersonation id', /impersonation_id: '[0-9a-f]{32}'/.test(log) && /admin_username: '__kf_e2e_trainee_admin__'/.test(log) && /target_username: '__kf_e2e_tr_trainee__'/.test(log) && /target_user_type: 'trainee'/.test(log));
    check('…with how each ended (returned, sign-out)', /reason: 'returned'/.test(log) && /reason: 'session_cleared'/.test(log));
    check('…and never a password, token or session id', !log.includes(PW) && !log.includes('e2e-dummy-token') && !/KFSESSID/.test(log));

    await syncSection(browser);

    sql('DELETE FROM order58_agents WHERE username LIKE \'\\_\\_kf\\_e2e\\_um\\_%\'');
    await browser.close();
    console.log(failures ? failures + ' FAILURE(S)' : 'ALL PASS');
    process.exit(failures ? 1 : 0);
})().catch((e) => { console.error(e); process.exit(2); });
