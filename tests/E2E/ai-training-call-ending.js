/*
 * AI Order Training — how the floating panel ENDS a call after the order was placed during the conversation, checked
 * on the panel's own functions (extracted by name from assets/ai-training/call-panel.js) with a simulated clock and
 * voice-engine events. No browser, no server, no network, no paid call.
 *
 * The cases come from real calls (2026-12-08): the employee started talking just as the customer's goodbye was asked
 * (the panel used to hang up mid-sentence), and the customer once "answered" with end_call alone (a silent hang-up).
 * Also: one goodbye only, a goodbye talked over near its end counts, the line is always released.
 *
 *   node tests/E2E/ai-training-call-ending.js [path/to/call-panel.js]
 */
'use strict';
const fs = require('fs');
const path = require('path');
const vm = require('vm');
const file = process.argv[2] || path.join(__dirname, '..', '..', 'assets', 'ai-training', 'call-panel.js');
const src = fs.readFileSync(file, 'utf8');
function extract(name) {
    const at = src.indexOf('function ' + name + '(');
    if (at < 0) return '';
    let i = src.indexOf('{', at), depth = 0;
    for (; i < src.length; i++) { if (src[i] === '{') depth++; else if (src[i] === '}') { depth--; if (depth === 0) break; } }
    return src.slice(at, i + 1);
}
const names = ['goodbye', 'askGoodbye', 'goodbyeProgress', 'maybeEnd', 'onEvent', 'tool', 'activity'];
const missing = names.filter((n) => !extract(n));
if (missing.length) { console.log('FAIL call-panel.js no longer has: ' + missing.join(', ') + ' — update this test'); process.exit(1); }
const code = names.map(extract).join('\n\n');

function run(label, script) {
    let now = 1_000_000, timers = [], seq = 0;
    const log = [];
    const ctx = {
        Date: { now: () => now },
        JSON, Math, Object, String, Array, Number,
        window: {
            setTimeout: (fn, ms) => { const id = ++seq; timers.push({ id, at: now + ms, fn }); return id; },
            clearTimeout: (id) => { timers = timers.filter((t) => t.id !== id); },
        },
        send: (me, ev) => { log.push({ t: now, what: 'send', type: ev.type, goodbye: !!(ev.response && /placed your order/.test(ev.response.instructions || '')) }); },
        hangUp: (me, msg, reason) => { if (!me.call) return; log.push({ t: now, what: 'hangUp', reason }); me.call = null; },
        setState: () => {}, bubble: () => {}, line: () => {}, drop: () => {}, completedView: () => log.push({ t: now, what: 'completedView' }),
        request: (url, method, body) => Promise.resolve({ ok: true, data: { allow: false, output: { ok: true } } }),
    };
    vm.createContext(ctx);
    vm.runInContext(code + '\nthis.api = { goodbye, onEvent };', ctx);
    const me = { call: { transcript: [], slots: {}, lastActivity: now, aiSpeaking: false, userSpeaking: false, responding: false }, training: 'COMPLETED', session: { urls: { tool: '/tool' } }, token: 't' };
    const c = me.call;
    const ev = (e) => ctx.api.onEvent(me, e);
    const advance = async (ms) => {
        const end = now + ms;
        for (;;) {
            timers.sort((a, b) => a.at - b.at);
            const t = timers[0];
            if (!t || t.at > end) break;
            timers.shift(); now = t.at; t.fn();
            await Promise.resolve(); await Promise.resolve();
        }
        now = end;
        await Promise.resolve(); await Promise.resolve();
    };
    return script({ me, c, ev, advance, goodbye: () => ctx.api.goodbye(me), log, now: () => now }).then(() => {
        const asks = log.filter((x) => x.what === 'send' && x.goodbye);
        const hang = log.find((x) => x.what === 'hangUp');
        return { label, asks: asks.length, hangAt: hang ? hang.t - 1_000_000 : null, reason: hang && hang.reason, log };
    });
}

const results = [];
const check = (name, ok, detail) => { results.push({ name, ok, detail }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (detail ? '  [' + detail + ']' : '')); };

(async () => {
    let A_cut, A_during, A_beforeStop;
    // A — the real call B race: the goodbye is asked, the employee starts talking 90 ms later (it is cancelled),
    // talks for 3 s, the customer answers them with a goodbye + end_call.
    const A = await run('race', async ({ c, ev, advance, goodbye, log, now }) => {
        await advance(1500);              // 1.5 s of quiet after "Yes, that's right."
        goodbye();                        // the poll found the order
        await advance(10);
        ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(80);
        ev({ type: 'input_audio_buffer.speech_started' });
        await advance(6);
        ev({ type: 'response.done', response: { id: 'g1', status: 'cancelled', output: [] } });
        A_cut = log.find((x) => x.what === 'hangUp');
        await advance(3000);              // the employee: "Great, thanks. It will be about forty minutes."
        A_during = log.find((x) => x.what === 'hangUp');
        ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(10);
        ev({ type: 'response.created', response: { id: 'r9' } });   // the automatic answer to the employee
        await advance(700);
        ev({ type: 'output_audio_buffer.started' });
        await advance(400);
        ev({ type: 'response.done', response: { id: 'r9', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'x', arguments: '{"reason":"order_complete"}' }] } });
        await advance(2000);              // the goodbye audio plays
        A_beforeStop = log.find((x) => x.what === 'hangUp');
        ev({ type: 'output_audio_buffer.stopped' });
        await advance(3000);
    });
    check('race: the call is NOT ended when the employee talks over the goodbye', !A_cut && !A_during, A.hangAt === null ? 'never hung up' : 'hung up at ' + A.hangAt + ' ms');
    check('race: the customer is not cut off while saying goodbye', !A_beforeStop);
    check('race: the line closes after the customer\'s answer, with ONE goodbye request', A.hangAt !== null && A.asks === 1 && A.reason === 'order_submitted', 'asks=' + A.asks + ' hangAt=' + A.hangAt + ' reason=' + A.reason);

    // B — cancelled, and no automatic answer comes after the employee stops: asked once more, then closes.
    const B = await run('race-no-answer', async ({ ev, advance, goodbye }) => {
        await advance(1500);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(80); ev({ type: 'input_audio_buffer.speech_started' });
        await advance(6); ev({ type: 'response.done', response: { id: 'g1', status: 'cancelled', output: [] } });
        await advance(1500); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(2000);              // nothing comes back
        ev({ type: 'response.created', response: { id: 'g2' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'g2', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1500); ev({ type: 'output_audio_buffer.stopped' });
        await advance(2000);
    });
    check('no answer after a cut goodbye: asked again once, then the line closes', B.asks === 2 && B.hangAt !== null, 'asks=' + B.asks + ' hangAt=' + B.hangAt);

    // C — the ordinary case (nobody talks over it): asked once, said, closed — as before.
    const C = await run('normal', async ({ ev, advance, goodbye }) => {
        await advance(2000);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'g1', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1500); ev({ type: 'output_audio_buffer.stopped' });
        await advance(2000);
    });
    check('ordinary case: one goodbye request, the line closes right after it', C.asks === 1 && C.hangAt !== null && C.hangAt < 2000 + 10 + 800 + 1500 + 1000, 'asks=' + C.asks + ' hangAt=' + C.hangAt);

    // D — the customer had already said goodbye (end_call) when the order was found: no request at all.
    const D = await run('already-said', async ({ c, ev, advance, goodbye }) => {
        c.saidGoodbye = true;
        await advance(500);
        goodbye();
        await advance(2000);
    });
    check('goodbye already said: nothing asked, the line closes', D.asks === 0 && D.hangAt !== null, 'asks=' + D.asks + ' hangAt=' + D.hangAt);

    // E — the employee keeps talking: the line is still released (cap).
    const E = await run('chatty', async ({ ev, advance, goodbye }) => {
        await advance(1500);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(80); ev({ type: 'input_audio_buffer.speech_started' });
        await advance(6); ev({ type: 'response.done', response: { id: 'g1', status: 'cancelled', output: [] } });
        for (let i = 0; i < 8; i++) { await advance(5000); ev({ type: 'input_audio_buffer.speech_started' }); }
        await advance(5000);
    });
    check('an employee who keeps talking: the line is still released within 31 s', E.hangAt !== null && E.hangAt <= 1500 + 31000, 'hangAt=' + E.hangAt);

    // F — the real verification call: cut goodbye, then the customer "answers" the employee with ONLY end_call
    // (nothing said). The line must not close silently: one spoken goodbye is asked for at once, then it closes.
    let F_silent;
    const F = await run('silent-hangup', async ({ ev, advance, goodbye, log }) => {
        await advance(1500);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(390); ev({ type: 'input_audio_buffer.speech_started' });
        await advance(10); ev({ type: 'response.done', response: { id: 'g1', status: 'cancelled', output: [] } });
        await advance(3600); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(10); ev({ type: 'response.created', response: { id: 'r9' } });
        await advance(840); ev({ type: 'response.done', response: { id: 'r9', status: 'completed', output: [{ type: 'function_call', name: 'end_call', call_id: 'x', arguments: '{"reason":"order_complete"}' }] } });
        await advance(1500);
        F_silent = { hung: !!log.find((x) => x.what === 'hangUp'), asks: log.filter((x) => x.what === 'send' && x.goodbye).length };
        ev({ type: 'response.created', response: { id: 'g2' } });
        await advance(600); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'g2', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1500); ev({ type: 'output_audio_buffer.stopped' });
        await advance(2000);
    });
    check('silent hang-up after the order: the line stays open and ONE spoken goodbye is asked for', !F_silent.hung && F_silent.asks === 2, JSON.stringify(F_silent));
    check('…then the line closes after that goodbye', F.hangAt !== null && F.asks === 2 && F.reason === 'order_submitted', 'asks=' + F.asks + ' hangAt=' + F.hangAt);

    // G — the asked goodbye is answered with nothing said: asked once more (bounded), then it closes after it.
    const G = await run('asked-silent', async ({ ev, advance, goodbye }) => {
        await advance(2000);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(500); ev({ type: 'response.done', response: { id: 'g1', status: 'completed', output: [] } });
        await advance(2000); ev({ type: 'response.created', response: { id: 'g2' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'g2', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1500); ev({ type: 'output_audio_buffer.stopped' });
        await advance(2000);
    });
    check('an asked goodbye with nothing said is asked again once, then the line closes', G.asks === 2 && G.hangAt !== null, 'asks=' + G.asks + ' hangAt=' + G.hangAt);

    // H — a spoken goodbye + end_call before anything else (call A pattern): no request, closes after it.
    const H = await run('spoken-end-call', async ({ c, ev, advance, goodbye }) => {
        await advance(1500);
        ev({ type: 'response.created', response: { id: 'r1' } });
        goodbye();
        await advance(300); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'r1', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'x', arguments: '{"reason":"order_complete"}' }] } });
        await advance(1500); ev({ type: 'output_audio_buffer.stopped' });
        await advance(3000);
    });
    check('the customer\'s own spoken goodbye + end_call: nothing asked, the line closes after it (no second goodbye)', H.asks === 0 && H.hangAt !== null, 'asks=' + H.asks + ' hangAt=' + H.hangAt);

    // I — the employee says "Bye!" over the END of the customer's goodbye (1.5 s of it heard): it counts, no repeat.
    const I = await run('bye-over-goodbye-end', async ({ ev, advance, goodbye }) => {
        await advance(2000);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(1500); ev({ type: 'input_audio_buffer.speech_started' });
        await advance(10); ev({ type: 'response.done', response: { id: 'g1', status: 'cancelled', output: [{ type: 'message' }] } });
        await advance(20); ev({ type: 'output_audio_buffer.cleared' });
        await advance(3000);
    });
    check('the employee talks over the end of the goodbye: it counts — not asked again, the line closes', I.asks === 1 && I.hangAt !== null && I.hangAt < 2000 + 10 + 500 + 1500 + 1500, 'asks=' + I.asks + ' hangAt=' + I.hangAt);

    // J — cut right after it began (0.2 s heard): asked again once, the line closes after the second one.
    const J = await run('cut-at-start', async ({ ev, advance, goodbye }) => {
        await advance(2000);
        goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(200); ev({ type: 'input_audio_buffer.speech_started' });
        await advance(10); ev({ type: 'response.done', response: { id: 'g1', status: 'cancelled', output: [{ type: 'message' }] } });
        await advance(20); ev({ type: 'output_audio_buffer.cleared' });
        await advance(1500); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(10); ev({ type: 'response.created', response: { id: 'r2' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'r2', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1200); ev({ type: 'output_audio_buffer.stopped' });
        await advance(2000);
    });
    check('a goodbye cut right at its start: the customer\'s answer to the employee is the goodbye, the line closes', J.asks === 1 && J.hangAt !== null, 'asks=' + J.asks + ' hangAt=' + J.hangAt);

    const failed = results.filter((r) => !r.ok).length;
    console.log(failed ? failed + ' FAILED' : 'ALL PASS ' + results.length);
    process.exit(failed ? 1 : 0);
})();
