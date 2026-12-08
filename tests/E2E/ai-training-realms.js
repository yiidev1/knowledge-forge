/*
 * AI Order Training as the two Order58 realms: an operation user and an agent.
 *
 * Neither can sign in here (their login asks Order58), so the seed writes each a session file and the
 * browser presents its cookie. The gates still re-read the local mirror on every request, exactly as
 * for a real sign-in.
 *
 * No request reaches Order58: Chrome resolves no host but 127.0.0.1, and every `/run` is aborted in
 * the browser, so a job the operation user starts stays PENDING and is never worked.
 *
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training.php > "$KF_FIXTURES"
 *   KF_FIXTURES=... KF_BASE=http://127.0.0.1:8080 node tests/E2E/ai-training-realms.js
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training.php --cleanup
 */
const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const OUT = process.env.KF_SHOTS || path.join(__dirname, '_shots');

let failures = 0;
function check(name, ok, detail) {
    console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + detail + ']'));
    if (!ok) failures++;
}

async function realm(browser, sid) {
    const context = await browser.createBrowserContext();
    const page = await context.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => {
        const text = m.text();
        const url = (m.location() || {}).url || '';
        // Expected, not faults: the step this check aborts on purpose, the addresses it asks for in
        // order to be refused (404), and the shared 404 page's own inline-style report, which every
        // not-found page in the application has.
        if (m.type() !== 'error' || text.startsWith('Failed to load resource') || url.includes('/' + fx.otherStore + '/')) return;
        errors.push('console: ' + text + ' @ ' + url);
    });
    await page.setRequestInterception(true);
    let steps = 0;
    page.on('request', (req) => {
        if (/\/ai-training\/sync\/\d+\/run$/.test(new URL(req.url()).pathname)) {
            steps++;
            req.abort();
            return;
        }
        req.continue();
    });
    await page.setCookie({ name: 'KFSESSID', value: sid, url: BASE });
    return { context, page, errors, steps: () => steps };
}

/** A POST from inside the page, with the page's own CSRF token, the way the module's script sends one. */
function post(page, url, fields) {
    return page.evaluate(async (url, fields) => {
        const token = (document.querySelector('input[name="_csrf"]') || {}).value || '';
        const body = new FormData();
        Object.keys(fields).forEach((k) => body.append(k, fields[k]));
        const r = await fetch(url, { method: 'POST', body, credentials: 'same-origin', redirect: 'manual',
            headers: { Accept: 'application/json', 'X-Requested-With': 'fetch', 'X-CSRF-Token': token } });
        let data = null;
        try { data = await r.json(); } catch (e) { data = null; }
        return { status: r.status, type: r.type, data };
    }, url, fields);
}

(async () => {
    fs.mkdirSync(OUT, { recursive: true });
    const browser = await puppeteer.launch({
        executablePath: '/usr/bin/google-chrome',
        headless: 'new',
        args: ['--no-sandbox', '--disable-dev-shm-usage', '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1'],
        defaultViewport: { width: 1500, height: 1000 },
    });

    // ---- operation user ----------------------------------------------------------------------------
    console.log('Operation user');
    const op = await realm(browser, fx.sessions.operation);
    await op.page.goto(BASE + '/ai-training', { waitUntil: 'networkidle0' });
    const opPage = await op.page.evaluate(() => ({
        url: location.pathname,
        h1: (document.querySelector('h1') || {}).textContent,
        buttons: [...document.querySelectorAll('.page-header__actions .btn')].map((b) => b.textContent.trim()),
        nav: [...document.querySelectorAll('.sidebar a, nav a')].map((a) => a.textContent.trim()).filter(Boolean),
        rows: [...document.querySelectorAll('.aot-table tbody tr')].map((r) => r.textContent.replace(/\s+/g, ' ')),
    }));
    check('an operation user reaches AI Order Training', opPage.url === '/ai-training' && (opPage.h1 || '').trim() === 'AI Order Training', opPage.url);
    check('with all three sync buttons', opPage.buttons.length === 3, opPage.buttons.join(' | '));
    check('and the sidebar entry', opPage.nav.some((t) => t.includes('AI Order Training')), opPage.nav.join(','));
    check('operation users see every store', opPage.rows.some((r) => r.includes('#' + fx.otherOrder)) && opPage.rows.some((r) => r.includes('#' + fx.ready)));
    await op.page.screenshot({ path: path.join(OUT, 'aot-operation.png'), fullPage: true });

    const started = await post(op.page, '/ai-training/sync', { store: String(fx.store), date_from: '2026-11-01', date_to: '2026-11-07' });
    check('an operation user can start an Original Order sync', started.status === 200 && started.data && started.data.job && started.data.job.status === 'PENDING', JSON.stringify(started).slice(0, 160));
    const caseStatus = await op.page.evaluate(async () => (await fetch('/ai-training/case-orders/status', { headers: { Accept: 'application/json' } })).status);
    check('and read the Case Order sync status through this module', caseStatus === 200, caseStatus);
    const adminOnly = await op.page.evaluate(async () => {
        const r = await fetch('/admin/order58/case-orders/status', { redirect: 'manual' });
        return r.type === 'opaqueredirect' ? 'redirect' : r.status;
    });
    check('the administrators\' own Case Order address still refuses them', adminOnly !== 200, adminOnly);
    // Back on the page, nothing about the sync is drawn on the page; the dialog is told about it.
    await op.page.goto(BASE + '/ai-training', { waitUntil: 'networkidle0' });
    const back = await op.page.evaluate(() => ({
        panel: !!document.querySelector('[data-aot-panel]'),
        active: document.querySelector('#aot-sync-dialog').getAttribute('data-aot-active'),
    }));
    check('the started job is offered to the dialog, not drawn on the page', !back.panel && back.active.includes('"id":' + started.data.job.id), back.active);
    check('and nothing was run from this check', op.steps() === 0, op.steps() + ' run requests');
    check('no script errors (operation)', op.errors.length === 0, op.errors.join(' || '));
    await op.context.close();

    // ---- agent ----------------------------------------------------------------------------------
    console.log('Agent');
    const ag = await realm(browser, fx.sessions.agent);
    await ag.page.goto(BASE + '/agent/ai-training', { waitUntil: 'networkidle0' });
    const agPage = await ag.page.evaluate(() => ({
        url: location.pathname,
        h1: (document.querySelector('h1') || {}).textContent,
        buttons: [...document.querySelectorAll('.page-header__actions .btn')].map((b) => b.textContent.trim()),
        dialog: !!document.querySelector('[data-aot-sync]'),
        nav: [...document.querySelectorAll('a')].map((a) => a.textContent.trim()).filter(Boolean),
        rows: [...document.querySelectorAll('.aot-table tbody tr')].map((r) => r.textContent.replace(/\s+/g, ' ')),
        storeOptions: [...document.querySelectorAll('#aot-filter-store option')].map((o) => o.value),
        start: [...document.querySelectorAll('form[action$="/train"]')].length > 0
            && [...document.querySelectorAll('form[action$="/train"]')].every((f) => f.getAttribute('action').startsWith('/agent/ai-training/order/original/')),
    }));
    check('an agent reaches their AI Order Training', agPage.url === '/agent/ai-training' && (agPage.h1 || '').trim() === 'AI Order Training', agPage.url);
    check('with no sync button and no sync dialog', agPage.buttons.length === 0 && !agPage.dialog, agPage.buttons.join(' | '));
    check('and the sidebar entry', agPage.nav.some((t) => t.includes('AI Order Training')));
    check('an agent sees the store with practice material', agPage.rows.some((r) => r.includes('#' + fx.ready)));
    check('and not the store without it', !agPage.rows.some((r) => r.includes('#' + fx.otherOrder)) && !agPage.storeOptions.includes(String(fx.otherStore)));
    check('Start Training forms stay inside the agent area', agPage.start);
    await ag.page.screenshot({ path: path.join(OUT, 'aot-agent.png'), fullPage: true });

    const outside = await ag.page.goto(BASE + '/agent/ai-training/order/original/' + fx.otherStore + '/' + fx.otherOrder, { waitUntil: 'networkidle0' });
    check('a typed address for an out-of-scope store is not found', outside.status() === 404, outside.status());

    await ag.page.goto(BASE + '/agent/ai-training/order/original/' + fx.store + '/' + fx.ready, { waitUntil: 'networkidle0' });
    const prep = await ag.page.evaluate(() => (document.querySelector('.aot-prepare') || { textContent: '' }).textContent.replace(/\s+/g, ' '));
    check('the agent preparation page opens, without the customer', prep.includes('#' + fx.ready) && !prep.includes(fx.phone));

    const practice = await post(ag.page, '/agent/ai-training/order/original/' + fx.store + '/' + fx.ready + '/practice', {});
    check('an agent can open the Practice Order', practice.status === 200 && practice.data && practice.data.url === 'https://' + fx.host + '/admin/demo/order/make/' + fx.ready + '-' + fx.phone, JSON.stringify(practice).slice(0, 160));

    const sync = await post(ag.page, '/ai-training/sync', { store: String(fx.store), date_from: '2026-11-01', date_to: '2026-11-01' });
    check('an agent cannot start a sync (staff address refuses)', sync.status !== 200 || !sync.data || !sync.data.job, JSON.stringify(sync).slice(0, 120));
    const agentSync = await post(ag.page, '/agent/ai-training/sync', { store: String(fx.store), date_from: '2026-11-01', date_to: '2026-11-01' });
    check('and there is no agent sync address', agentSync.status === 404 || agentSync.type === 'opaqueredirect', agentSync.status);
    const demo = await post(ag.page, '/order-testing/sync-demo-orders', {});
    check('nor a demo sync', demo.status !== 200 || demo.type === 'opaqueredirect', demo.status + '/' + demo.type);
    const caseSync = await ag.page.evaluate(async () => {
        const r = await fetch('/ai-training/case-orders/status', { redirect: 'manual' });
        return r.type === 'opaqueredirect' ? 'redirect' : r.status;
    });
    check('nor the Case Order sync', caseSync !== 200, caseSync);
    check('no script errors (agent)', ag.errors.length === 0, ag.errors.join(' || '));
    await ag.context.close();

    await browser.close();
    console.log(failures === 0 ? '\nALL PASS' : '\n' + failures + ' FAILURE(S)');
    process.exit(failures === 0 ? 0 : 1);
})().catch((e) => {
    console.error(e);
    process.exit(2);
});
