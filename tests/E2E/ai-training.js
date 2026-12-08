/*
 * AI Order Training in a real browser: layout, the sync dialog's validation and progress, Start
 * Training and Open Practice Order.
 *
 * ## No request reaches Order58
 *
 *  - Every `/ai-training/sync…` request is intercepted in the browser and answered with a made-up job,
 *    so the server never starts or steps a real synchronisation.
 *  - Chrome resolves no host but 127.0.0.1, so the Practice Order tab cannot load the external page;
 *    the check reads the address it was sent to.
 *
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training.php > "$KF_FIXTURES"
 *   KF_FIXTURES=... KF_BASE=http://127.0.0.1:8080 node tests/E2E/ai-training.js
 *   DB_NAME=knowledge_forge_test php tests/E2E/seed-ai-training.php --cleanup
 */
const fs = require('fs');
const path = require('path');
const puppeteer = require('puppeteer-core');

const BASE = process.env.KF_BASE || 'http://127.0.0.1:8080';
const fx = JSON.parse(fs.readFileSync(process.env.KF_FIXTURES, 'utf8'));
const OUT = process.env.KF_SHOTS || path.join(__dirname, '_shots');
const JOB = 990001;

let failures = 0;
function check(name, ok, detail) {
    console.log((ok ? '  PASS  ' : '  FAIL  ') + name + (detail === undefined ? '' : '   [' + detail + ']'));
    if (!ok) failures++;
}
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

function job(overrides) {
    return Object.assign({
        id: JOB, store: fx.store, dateFrom: '2026-11-01', dateTo: '2026-11-07', status: 'PENDING',
        statusLabel: 'Waiting to start', finished: false, stage: 'LIST', ordersReceived: 0, ordersProcessed: 0,
        ordersInserted: 0, ordersUpdated: 0, ordersUnchanged: 0, ordersSkipped: 0, itemsSynced: 0,
        itemsSkipped: 0, itemsFailed: 0, itemsPending: 0, errors: 0, message: null, retryAfter: null,
        elapsedSeconds: null, failedOrders: [],
    }, overrides || {});
}

const RUNNING = job({ status: 'RUNNING', statusLabel: 'Running', stage: 'ITEMS', ordersReceived: 4, ordersProcessed: 4, ordersInserted: 4, itemsSynced: 1, itemsPending: 3, elapsedSeconds: 1 });
const COMPLETED = job({ status: 'COMPLETED', statusLabel: 'Completed', finished: true, stage: 'DONE', ordersReceived: 4, ordersProcessed: 4, ordersInserted: 4, itemsSynced: 4, elapsedSeconds: 3 });
const PARTIAL = job({ status: 'PARTIAL', statusLabel: 'Finished with problems', finished: true, stage: 'DONE', ordersReceived: 4, ordersProcessed: 4, ordersInserted: 4, itemsSynced: 3, itemsFailed: 1, errors: 1, elapsedSeconds: 3, message: '1 order could not be fetched with its details and is not ready for training. Sync again to retry.', failedOrders: [{ order: 17357971, error: 'Order58 returned a server error (HTTP 503).' }] });

(async () => {
    fs.mkdirSync(OUT, { recursive: true });
    const browser = await puppeteer.launch({
        executablePath: '/usr/bin/google-chrome',
        headless: 'new',
        args: [
            '--no-sandbox', '--disable-dev-shm-usage', '--window-size=1500,1000',
            // Nothing but the local application can be reached from this browser.
            '--host-resolver-rules=MAP * ~NOTFOUND , EXCLUDE 127.0.0.1',
        ],
        defaultViewport: { width: 1500, height: 1000 },
    });
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
    page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
    await page.evaluateOnNewDocument(() => {
        window.__csp = [];
        document.addEventListener('securitypolicyviolation', (e) => window.__csp.push(e.violatedDirective));
    });

    // ---- the sync endpoints never reach the server ------------------------------------------------
    // Start answers at once; run answers after a while with the final state; status draws progress
    // meanwhile — the same three calls the real dialog makes, answered here and never sent on.
    const seen = { start: 0, run: 0, status: 0, other: 0 };
    let scenario = { final: COMPLETED, runAfterMs: 2600 };
    let runStartedAt = 0;
    await page.setRequestInterception(true);
    page.on('request', (req) => {
        const url = new URL(req.url());
        const json = (body) => req.respond({ status: 200, contentType: 'application/json', body: JSON.stringify(body) });
        if (url.pathname === '/ai-training/sync' && req.method() === 'POST') {
            seen.start++;
            setTimeout(() => json({ joined: false, job: job() }), 150);
            return;
        }
        if (url.pathname === '/ai-training/sync/' + JOB + '/run' && req.method() === 'POST') {
            seen.run++;
            runStartedAt = Date.now();
            setTimeout(() => json({ job: scenario.final }), scenario.runAfterMs);
            return;
        }
        if (url.pathname === '/ai-training/sync/' + JOB && req.method() === 'GET') {
            seen.status++;
            const elapsed = Date.now() - runStartedAt;
            json({ job: elapsed < 1000 ? job({ status: 'RUNNING', statusLabel: 'Running' }) : (elapsed < scenario.runAfterMs ? RUNNING : scenario.final) });
            return;
        }
        if (url.pathname.startsWith('/ai-training/sync') || url.pathname.startsWith('/ai-training/case-orders/sync')) {
            seen.other++;
            req.abort();
            return;
        }
        req.continue();
    });

    // ---- sign in, the listing ------------------------------------------------------------------------
    await page.goto(BASE + '/login', { waitUntil: 'networkidle0' });
    await page.type('input[name="username"]', fx.admin);
    await page.type('input[name="password"]', fx.password);
    await Promise.all([page.waitForNavigation({ waitUntil: 'networkidle0' }), page.click('form button[type="submit"]')]);

    // The dashboard the sign-in lands on has an inline-style CSP report of its own (it predates this
    // module, as do the ones on Manage Orders and Practice Orders); only this module's pages are judged.
    errors.length = 0;
    await page.goto(BASE + '/ai-training?store=' + fx.store, { waitUntil: 'networkidle0' });
    await page.evaluate(() => document.fonts.ready);
    await page.screenshot({ path: path.join(OUT, 'aot-list.png'), fullPage: true });

    const list = await page.evaluate(() => {
        const content = document.querySelector('.content');
        const buttons = [...document.querySelectorAll('.page-header__actions .btn')].map((b) => ({ text: b.textContent.trim(), top: Math.round(b.getBoundingClientRect().top), h: Math.round(b.getBoundingClientRect().height) }));
        const rows = [...document.querySelectorAll('.aot-table tbody tr')].map((r) => r.textContent.replace(/\s+/g, ' ').trim());
        return {
            title: document.querySelector('h1').textContent.trim(),
            ratio: content.getBoundingClientRect().width / content.parentElement.getBoundingClientRect().width,
            buttons,
            rows,
            overflow: document.documentElement.scrollWidth - window.innerWidth,
            csp: window.__csp.slice(),
            stylesheet: [...document.styleSheets].some((s) => (s.href || '').includes('/ai-training/')),
        };
    });
    check('title', list.title === 'AI Order Training', list.title);
    check('the page uses most of the width', list.ratio > 0.9, list.ratio.toFixed(3));
    check('three sync buttons', list.buttons.length === 3, list.buttons.map((b) => b.text).join(' | '));
    check('the buttons share one row and one height', new Set(list.buttons.map((b) => b.top)).size === 1 && new Set(list.buttons.map((b) => b.h)).size === 1, JSON.stringify(list.buttons));
    check('the ready order is listed as Ready', list.rows.some((r) => r.includes('#' + fx.ready) && r.includes('Ready') && !r.includes('Not Ready')));
    check('the order without a phone is Not Ready, with its reason', list.rows.some((r) => r.includes('#' + fx.notReady) && r.includes('Not Ready') && r.includes('Phone unavailable')));
    check('no customer phone on the list', !list.rows.some((r) => r.includes(fx.phone)));
    check('no horizontal page overflow', list.overflow <= 0, list.overflow);
    check('the module stylesheet is loaded', list.stylesheet);
    check('no CSP violations on the list', list.csp.length === 0, list.csp.join(','));

    check('the page itself carries no sync section', !(await page.evaluate(() => document.body.textContent.includes('Latest Original Order synchronisation') || !!document.querySelector('.aot > .aot-job, [data-aot-panel]'))));

    // ---- the sync dialog: size and layout ---------------------------------------------------------
    await page.click('[data-practice-dialog-open="aot-sync-dialog"]');
    await wait(250);
    check('the dialog opens', await page.$eval('#aot-sync-dialog', (d) => d.open));
    const measure = () => page.evaluate(() => {
        const d = document.querySelector('#aot-sync-dialog');
        const r = (sel) => { const e = d.querySelector(sel); const b = e.getBoundingClientRect(); return { top: b.top, bottom: b.bottom, left: b.left, right: b.right, h: b.height }; };
        return {
            width: d.getBoundingClientRect().width,
            height: d.getBoundingClientRect().height,
            scrolls: d.scrollHeight > d.clientHeight + 1,
            viewport: window.innerHeight,
            form: r('[data-aot-sync-form]'), status: r('.aot-sync-status'),
            submit: r('[data-aot-submit]'), to: r('#aot-sync-to'), bottom: d.getBoundingClientRect().bottom,
            drawnWhileHidden: [...d.querySelectorAll('[hidden]')].filter((e) => e.getBoundingClientRect().height > 0).map((e) => e.className),
        };
    });
    const wide = await measure();
    check('the dialog is wide: form and progress side by side', wide.width >= 1000 && wide.status.left >= wide.form.right - 1, Math.round(wide.width) + 'px');
    check('no inner scrolling in the dialog', !wide.scrolls, Math.round(wide.height) + 'px of ' + wide.viewport);
    check('nothing hidden in the dialog is drawn', wide.drawnWhileHidden.length === 0, wide.drawnWhileHidden.join(','));

    // The store list opens over the dialog, not inside a scroll box: the fields below stay where they are.
    const toBefore = wide.to.top;
    await page.click('#aot-sync-dialog .practice-store__summary');
    await wait(200);
    const storeList = await page.evaluate(() => {
        const d = document.querySelector('#aot-sync-dialog');
        const panel = d.querySelector('.practice-store__panel');
        const b = panel.getBoundingClientRect();
        return { open: !panel.hidden, bottom: b.bottom, viewport: window.innerHeight, scrolls: d.scrollHeight > d.clientHeight + 1, to: d.querySelector('#aot-sync-to').getBoundingClientRect().top };
    });
    check('the store list opens fully on screen', storeList.open && storeList.bottom <= storeList.viewport, Math.round(storeList.bottom) + ' / ' + storeList.viewport);
    check('opening it moves nothing and adds no scrolling', !storeList.scrolls && Math.abs(storeList.to - toBefore) < 1);
    await page.screenshot({ path: path.join(OUT, 'aot-sync-dialog-store-open.png') });
    await page.keyboard.press('Escape');
    await wait(150);
    if (!(await page.$eval('#aot-sync-dialog', (d) => d.open))) {
        await page.click('[data-practice-dialog-open="aot-sync-dialog"]');
        await wait(200);
    }

    // ---- the sync dialog: validation ----------------------------------------------------------------
    await page.click('[data-aot-submit]');
    await wait(100);
    const empty = await page.evaluate(() => ({
        store: !document.querySelector('[data-aot-error="store"]').hidden,
        dates: !document.querySelector('[data-aot-error="dates"]').hidden,
    }));
    check('an empty form shows both errors in the dialog', empty.store && empty.dates);
    check('an invalid form sends nothing', seen.start === 0);

    await page.evaluate((store) => {
        const select = document.querySelector('#aot-sync-store');
        select.value = String(store);
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }, fx.store);
    const setDates = (from, to) => page.evaluate((from, to) => {
        const f = document.querySelector('#aot-sync-from');
        const t = document.querySelector('#aot-sync-to');
        f.value = from;
        f.dispatchEvent(new Event('change', { bubbles: true }));
        if (to !== null) { t.value = to; }
        return { min: t.min, max: t.max, to: t.value };
    }, from, to);

    const limits = await setDates('2026-11-01', null);
    check('the end date follows the start: never before it, at most 7 dates', limits.min === '2026-11-01' && limits.max === '2026-11-07', JSON.stringify(limits));

    await setDates('2026-11-01', '2026-11-09');
    await page.click('[data-aot-submit]');
    await wait(100);
    const tooLong = await page.$eval('[data-aot-error="dates"]', (e) => (e.hidden ? '' : e.textContent));
    check('an 8+ date range is refused in the dialog', tooLong.includes('at most 7'), tooLong);
    check('still nothing sent', seen.start === 0);

    // ---- start, live progress, completion ---------------------------------------------------------
    await setDates('2026-11-01', '2026-11-07');
    await page.evaluate(() => { const b = document.querySelector('[data-aot-submit]'); b.click(); b.click(); });
    // The poll draws the run's progress while the run request is still open.
    await page.waitForFunction(() => document.querySelector('#aot-sync-dialog [data-aot-stage]').textContent.includes('Fetching order details'), { timeout: 2400 }).catch(() => {});
    const live = await page.evaluate(() => {
        const d = document.querySelector('#aot-sync-dialog');
        return {
            submitDisabled: d.querySelector('[data-aot-submit]').disabled,
            spinner: !d.querySelector('[data-aot-spinner]').hidden && d.querySelector('[data-aot-spinner]').getBoundingClientRect().width > 0,
            stage: d.querySelector('[data-aot-stage]').textContent,
            synced: d.querySelector('[data-aot-field="itemsSynced"]').textContent,
            badge: d.querySelector('[data-aot-badge]').textContent,
            scrolls: d.scrollHeight > d.clientHeight + 1,
        };
    });
    check('a double press starts one synchronisation, and runs it once', seen.start === 1 && seen.run === 1, seen.start + '/' + seen.run);
    check('Sync Orders is disabled while it runs', live.submitDisabled);
    check('a loader turns while it runs', live.spinner);
    check('live progress in the dialog', live.stage.includes('Fetching order details') && live.synced === '1' && live.badge === 'Running', live.stage + ' / ' + live.synced);
    check('the progress fits without inner scrolling', !live.scrolls);
    await page.screenshot({ path: path.join(OUT, 'aot-sync-dialog-running.png') });

    const nav = page.waitForNavigation({ waitUntil: 'networkidle0', timeout: 10000 }).then(() => true, () => false);
    const navigated = await nav;
    check('on completion the dialog closes and the list reloads', navigated);
    const after = await page.evaluate(() => ({
        url: location.search,
        toast: (() => { const t = document.querySelector('[data-aot-toast]'); return t && !t.hidden ? t.textContent : ''; })(),
        dialogOpen: document.querySelector('#aot-sync-dialog').open,
    }));
    check('the reloaded list shows the synchronised store', after.url.includes('store=' + fx.store) && after.url.includes('source=original'), after.url);
    check('a success notice says what arrived', after.toast.includes('Synchronised 4 orders') && after.toast.includes('4 new'), after.toast);
    check('the dialog is closed', !after.dialogOpen);
    await page.screenshot({ path: path.join(OUT, 'aot-after-sync.png') });
    const statusPolls = seen.status;
    await wait(2000);
    check('polling stopped once it finished', seen.status === statusPolls, seen.status + ' polls');

    // ---- a sync with problems stays in the dialog, with what failed -------------------------------
    scenario = { final: PARTIAL, runAfterMs: 1500 };
    await page.click('[data-practice-dialog-open="aot-sync-dialog"]');
    await wait(200);
    await page.evaluate((store) => {
        const select = document.querySelector('#aot-sync-store');
        select.value = String(store);
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }, fx.store);
    await setDates('2026-11-01', '2026-11-07');
    await page.click('[data-aot-submit]');
    await wait(2600);
    const partial = await page.evaluate(() => {
        const d = document.querySelector('#aot-sync-dialog');
        return {
            open: d.open,
            message: d.querySelector('[data-aot-message]').hidden ? '' : d.querySelector('[data-aot-message]').textContent,
            failed: [...d.querySelectorAll('[data-aot-failed] li')].map((li) => li.textContent),
            done: !d.querySelector('[data-aot-done-actions]').hidden,
            spinner: d.querySelector('[data-aot-spinner]').hidden,
        };
    });
    check('a partial sync stays open and says what failed', partial.open && partial.message.includes('Sync again') && partial.failed.length === 1 && partial.failed[0].includes('#17357971'), JSON.stringify(partial.failed));
    check('and offers to close and show the orders', partial.done && partial.spinner);
    await page.screenshot({ path: path.join(OUT, 'aot-sync-dialog-partial.png') });
    const doneNav = page.waitForNavigation({ waitUntil: 'networkidle0', timeout: 10000 }).then(() => true, () => false);
    await page.click('[data-aot-done]');
    check('closing it reloads the list', await doneNav);
    check('no other sync address was requested', seen.other === 0, seen.other);

    // ---- a short screen: still no inner scrolling for the essentials --------------------------------
    await page.setViewport({ width: 1500, height: 620 });
    await page.goto(BASE + '/ai-training?store=' + fx.store, { waitUntil: 'networkidle0' });
    await page.click('[data-practice-dialog-open="aot-sync-dialog"]');
    await wait(250);
    const short = await measure();
    check('on a 620px-high screen the whole dialog still fits', !short.scrolls && short.bottom <= short.viewport, Math.round(short.height) + 'px of ' + short.viewport);
    await page.keyboard.press('Escape');
    await page.setViewport({ width: 1500, height: 1000 });
    await page.goto(BASE + '/ai-training?store=' + fx.store, { waitUntil: 'networkidle0' });

    // ---- Start Training --------------------------------------------------------------------------
    // The listing's Start Training is a POST form button (create or resume the training session; this
    // fixture has no item lines, so a press here would be refused as "no items to practise"). The
    // preparation page these checks were written for is still served at the order's own address.
    const startForm = await page.evaluate((a) => {
        const f = document.querySelector('form[action="' + a + '"]');
        return f ? { method: (f.getAttribute('method') || '').toLowerCase(), button: (f.querySelector('button') || { textContent: '' }).textContent.trim() } : null;
    }, '/ai-training/order/original/' + fx.store + '/' + fx.ready + '/train');
    check('Start Training is a form button posting to this order\'s train action', !!startForm && startForm.method === 'post' && startForm.button === 'Start Training', JSON.stringify(startForm));
    await page.goto(BASE + '/ai-training/order/original/' + fx.store + '/' + fx.ready, { waitUntil: 'networkidle0' });
    const prep = await page.evaluate(() => ({
        h1: document.querySelector('h1').textContent.trim(),
        text: document.querySelector('.aot-prepare').textContent.replace(/\s+/g, ' '),
        csp: window.__csp.slice(),
    }));
    check('the preparation page opens', prep.h1 === 'Start Training');
    check('it shows the order, not the customer', prep.text.includes('#' + fx.ready) && !prep.text.includes(fx.phone));
    check('no CSP violations on the preparation page', prep.csp.length === 0, prep.csp.join(','));
    const prepHidden = await page.evaluate(() => [...document.querySelectorAll('.aot [hidden]')]
        .filter((e) => e.getBoundingClientRect().height > 0).map((e) => e.className));
    check('no empty error or notice is drawn on the preparation page', prepHidden.length === 0, prepHidden.join(','));
    await page.screenshot({ path: path.join(OUT, 'aot-prepare.png'), fullPage: true });

    // ---- Open Practice Order ----------------------------------------------------------------------
    const opened = new Promise((resolve) => {
        browser.on('targetcreated', async (target) => {
            if (target.type() !== 'page') return;
            const tab = await target.page();
            let opener = 'unknown';
            try { opener = await tab.evaluate(() => window.opener === null); } catch (e) { opener = 'navigated: ' + e.message.slice(0, 40); }
            // The tab is pointed at the Practice Order once the server answers; it cannot load it here.
            const deadline = Date.now() + 8000;
            while (Date.now() < deadline && !String(target.url()).startsWith('https://')) { await wait(100); }
            resolve({ url: target.url(), opener });
        });
    });
    await page.click('[data-aot-practice-open]');
    const tab = await Promise.race([opened, wait(10000).then(() => null)]);
    check('a new tab opens', tab !== null);
    if (tab) {
        check('the tab has no link back to this page', tab.opener === true, String(tab.opener));
        check('the tab is sent to the Practice Order', tab.url === 'https://' + fx.host + '/admin/demo/order/make/' + fx.ready + '-' + fx.phone, tab.url);
    }
    const prepError = await page.$eval('[data-aot-practice-error]', (e) => (e.hidden ? '' : e.textContent));
    check('no error on the preparation page', prepError === '', prepError);

    // ---- narrow screens --------------------------------------------------------------------------
    await page.setViewport({ width: 560, height: 900 });
    await page.goto(BASE + '/ai-training?store=' + fx.store, { waitUntil: 'networkidle0' });
    const narrow = await page.evaluate(() => {
        const lefts = [...document.querySelectorAll('.aot-filters .field')].map((f) => Math.round(f.getBoundingClientRect().left));
        return { overflow: document.documentElement.scrollWidth - window.innerWidth, columns: new Set(lefts).size };
    });
    check('filters stack into one column on a phone', narrow.columns === 1, narrow.columns);
    check('no horizontal page overflow on a phone (the table scrolls in its own box)', narrow.overflow <= 0, narrow.overflow);
    await page.screenshot({ path: path.join(OUT, 'aot-narrow.png'), fullPage: true });

    check('no script errors', errors.length === 0, errors.join(' || '));

    await browser.close();
    console.log(failures === 0 ? '\nALL PASS' : '\n' + failures + ' FAILURE(S)');
    process.exit(failures === 0 ? 0 : 1);
})().catch((e) => {
    console.error(e);
    process.exit(2);
});
