/*
 * AI Order Training — how the floating panel ENDS a call after the order was placed during the conversation, checked
 * on the panel's own functions (extracted by name from assets/ai-training/call-panel.js) with a simulated clock and
 * voice-engine events. No browser, no server, no network, no paid call.
 *
 * The cases come from real calls (2026-12-08): the employee started talking just as the customer's goodbye was asked
 * (the panel used to hang up mid-sentence), and the customer once "answered" with end_call alone (a silent hang-up).
 * Also: one goodbye only, a goodbye talked over near its end counts, the line is always released. And (2026-12-09,
 * Google Gemini only): a hang-up asked for before the order was submitted is held until the order arrives or a quiet
 * spell passes; OpenAI calls are unchanged.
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
const names = ['goodbye', 'askGoodbye', 'goodbyeProgress', 'maybeEnd', 'onEvent', 'tool', 'activity', 'isGemini', 'holdEnd', 'holdCheck', 'closing', 'tick', 'holdOn'];
const optional = [];
const missing = names.filter((n) => !extract(n));
if (missing.length) { console.log('FAIL call-panel.js no longer has: ' + missing.join(', ') + ' — update this test'); process.exit(1); }
const HOLD = (src.match(/var HOLD_AFTER_CUSTOMER_MS = \d+;\s*var HOLD_QUIET_MS = \d+;/) || [''])[0];
const HOLD_ON = (src.match(/var HOLD_ON = .*;/) || [''])[0];
const code = HOLD + '\n' + HOLD_ON + '\n' + names.concat(optional).map(extract).join('\n\n');

function run(label, script, opts) {
    opts = opts || {};
    let now = 1_000_000, timers = [], seq = 0;
    const log = [];
    const ctx = {
        Date: { now: () => now },
        JSON, Math, Object, String, Array, Number,
        window: {
            setTimeout: (fn, ms) => { const id = ++seq; timers.push({ id, at: now + ms, fn }); return id; },
            clearTimeout: (id) => { timers = timers.filter((t) => t.id !== id); },
        },
        send: (me, ev) => { log.push({ t: now, what: 'send', type: ev.type, goodbye: !!(ev.response && /placed your order/.test(ev.response.instructions || '')), quiet: !!(ev.response && /gone quiet/.test(ev.response.instructions || '')) }); },
        hangUp: (me, msg, reason) => { if (!me.call) return; log.push({ t: now, what: 'hangUp', reason }); me.call = null; },
        setState: () => {}, bubble: () => {}, line: () => {}, drop: () => {}, completedView: () => log.push({ t: now, what: 'completedView' }),
        request: (url, method, body) => Promise.resolve({ ok: true, data: { allow: !!opts.allow, output: { ok: true } } }),
        poll: () => { log.push({ t: now, what: 'poll' }); return Promise.resolve(); },
    };
    vm.createContext(ctx);
    vm.runInContext(code + '\nthis.api = { goodbye, onEvent, holdCheck, tick };', ctx);
    const track = { enabled: true };
    const me = { call: { transcript: [], slots: {}, lastActivity: now, aiSpeaking: false, userSpeaking: false, responding: false, mic: { getAudioTracks: () => [track] } }, training: opts.training || 'COMPLETED', session: { urls: { tool: '/tool' }, provider: opts.provider ? { id: opts.provider } : undefined, limits: { maxCallSeconds: 600, silenceAskSeconds: 25, silenceEndSeconds: 20, silenceWaitSeconds: 60 } }, polling: opts.polling ? 1 : null, token: 't', ui: { timer: {} } };
    const c = me.call;
    const ev = (e) => ctx.api.onEvent(me, e);
    // The panel's one-second tick, as far as a held hang-up is concerned.
    const ticks = async (ms) => { for (let k = 0; k < ms / 1000; k++) { await advance(1000); if (me.call) ctx.api.holdCheck(me, Math.floor((now - 1_000_000) / 1000)); } };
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
    // The employee speaks; the voice engine hears it only while the microphone reaches it, and (as both providers do)
    // answers it by itself — here with another goodbye, and end_call if asked.
    let replies = 0;
    const employeeSays = async (ms, withEndCall) => {
        if (!track.enabled) { await advance(ms); return false; }
        ev({ type: 'input_audio_buffer.speech_started' }); await advance(ms); ev({ type: 'input_audio_buffer.speech_stopped' });
        if (!me.call) { return false; }
        replies++;
        const id = 'auto' + replies;
        await advance(10); ev({ type: 'response.created', response: { id } });
        await advance(500); if (me.call) ev({ type: 'output_audio_buffer.started' });
        await advance(300); if (me.call) ev({ type: 'response.done', response: { id, status: 'completed', output: withEndCall ? [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: id, arguments: '{"reason":"order_complete"}' }] : [{ type: 'message' }] } });
        await advance(900); if (me.call) ev({ type: 'output_audio_buffer.stopped' });
        return true;
    };
    // The panel's whole one-second tick (silence check-ins included), from the call's start.
    const fullTicks = async (ms) => { for (let k = 0; k < ms / 1000; k++) { await advance(1000); if (me.call) ctx.api.tick(me); } };
    return script({ me, c, ev, advance, ticks, fullTicks, employeeSays, replies: () => replies, track, goodbye: () => ctx.api.goodbye(me), log, now: () => now }).then(() => {
        const asks = log.filter((x) => x.what === 'send' && x.goodbye);
        const hang = log.find((x) => x.what === 'hangUp');
        return { label, asks: asks.length, hangAt: hang ? hang.t - 1_000_000 : null, reason: hang && hang.reason, log };
    });
}

const results = [];
const check = (name, ok, detail) => { results.push({ name, ok, detail }); console.log((ok ? 'PASS ' : 'FAIL ') + name + (detail ? '  [' + detail + ']' : '')); };

(async () => {
    let A_cut, A_during, A_beforeStop, U_extra, U_mic, V_extra, W_extra, X_hangs, Y_mic, AA_mic, M_ask;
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

    // ---- Google Gemini: a hang-up asked for BEFORE the order was submitted is held (live calls, 2026-12-09) ----
    const GEM = { provider: 'gemini', training: 'IN_PROGRESS', allow: true, polling: true };
    const earlyBye = (ev) => ev({ type: 'response.done', response: { id: 'rb', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'e1', arguments: '{"reason":"order_complete"}' }] } });

    // K — "Yes, that's right. Thanks, bye!" + end_call; the employee then says the order is in (and submits it);
    // the customer answers them with a goodbye + end_call after the order was found.
    let K_early;
    const K = await run('gemini-held-then-order', async ({ ev, ticks, advance, goodbye, log, me }) => {
        earlyBye(ev);
        await ticks(3000);
        K_early = log.find((x) => x.what === 'hangUp');
        ev({ type: 'input_audio_buffer.speech_started' }); await ticks(3000); ev({ type: 'input_audio_buffer.speech_stopped' });
        me.training = 'COMPLETED'; goodbye();                       // the order was found while they talked
        await advance(10); ev({ type: 'response.created', response: { id: 'r2' } });
        await advance(600); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'r2', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'e2', arguments: '{"reason":"order_complete"}' }] } });
        await advance(1200); ev({ type: 'output_audio_buffer.stopped' });
        await advance(4000);
    }, GEM);
    check('gemini: an end_call before the order is submitted does NOT hang up', !K_early);
    check('gemini: once the order arrives, the customer\'s answer closes the line — no extra goodbye request', K.hangAt !== null && K.asks === 0 && K.reason === 'order_submitted', 'asks=' + K.asks + ' hangAt=' + K.hangAt + ' reason=' + K.reason);
    check('gemini: the order is checked for at once and every 2 s while the hang-up is held', K.log.filter((x) => x.what === 'poll').length >= 3, 'polls=' + K.log.filter((x) => x.what === 'poll').length);

    // L — the customer's goodbye was the last word and the order turns up: no second goodbye, the line closes.
    const L = await run('gemini-held-bye-last', async ({ ev, ticks, advance, goodbye, me }) => {
        earlyBye(ev);
        await ticks(4000);
        me.training = 'COMPLETED'; goodbye();
        await advance(5000);
    }, GEM);
    check('gemini: goodbye already said to the employee\'s last words: nothing asked, the line closes after a quiet moment', L.asks === 0 && L.hangAt !== null && L.hangAt >= 4000 + 2500 && L.hangAt <= 4000 + 3600 && L.reason === 'order_submitted', 'asks=' + L.asks + ' hangAt=' + L.hangAt + ' reason=' + L.reason);

    // R — the dry run's race: the order is found just as the employee starts "your order is in"; the voice engine
    // reports their speech 0.8 s later. They must not be cut off, and the customer answers them before the line closes.
    let R_during;
    const R = await run('gemini-held-order-mid-sentence', async ({ ev, ticks, advance, goodbye, log, me }) => {
        earlyBye(ev);
        await ticks(3000);
        me.training = 'COMPLETED'; goodbye();
        await advance(800); ev({ type: 'input_audio_buffer.speech_started' });
        await advance(3500);
        R_during = log.find((x) => x.what === 'hangUp');
        ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(10); ev({ type: 'response.created', response: { id: 'r3' } });
        await advance(600); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'r3', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1000); ev({ type: 'output_audio_buffer.stopped' });
        await advance(4000);
    }, GEM);
    check('gemini: the order found as the employee starts talking: they are not cut off; the line closes after the customer\'s answer, no extra goodbye', !R_during && R.hangAt !== null && R.hangAt > 3000 + 800 + 3500 + 1900 && R.asks === 0 && R.reason === 'order_submitted', 'hangAt=' + R.hangAt + ' asks=' + R.asks + ' reason=' + R.reason);

    // M — held, and the employee never says anything again (typing the order): the ordinary silence rule bounds it —
    // "are you still there?" after 25 s, the hang-up 20 s later. Never a quick release (live test 2026-12-10: a 10 s
    // release hung up on an employee who was submitting the order), never open forever.
    const M = await run('gemini-held-quiet', async ({ c, ev, fullTicks, log }) => {
        c.connectedAt = 1_000_000;
        earlyBye(ev);
        await fullTicks(50000);
        M_ask = (log.find((x) => x.what === 'send' && x.quiet) || {}).t;
    }, GEM);
    check('gemini: held with nobody talking: "are you still there?" after 25 s, the hang-up 20 s later (silence)', M_ask !== undefined && M_ask - 1_000_000 >= 25000 && M_ask - 1_000_000 <= 27000 && M.hangAt !== null && M.hangAt >= 45000 && M.hangAt <= 47500 && M.reason === 'silence', 'ask=' + (M_ask - 1_000_000) + ' hangAt=' + M.hangAt + ' reason=' + M.reason);

    // N — held; the employee speaks, then goes quiet: the same rule, counted from the employee's words.
    const N = await run('gemini-held-employee-quiet', async ({ c, ev, fullTicks }) => {
        c.connectedAt = 1_000_000;
        earlyBye(ev);
        await fullTicks(2000);
        ev({ type: 'input_audio_buffer.speech_started' }); await fullTicks(2000); ev({ type: 'input_audio_buffer.speech_stopped' });
        await fullTicks(52000);
    }, GEM);
    check('gemini: held after the employee\'s words: no hang-up for at least 45 s of their silence', N.hangAt !== null && N.hangAt >= 4000 + 45000, 'hangAt=' + N.hangAt);

    // S — the line is already closing (the customer's goodbye) when the order arrives: it closes as an order placed,
    // with no second goodbye and no delay.
    const S = await run('closing-then-order', async ({ ev, advance, goodbye, me }) => {
        ev({ type: 'response.done', response: { id: 'sb', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'sb', arguments: '{"reason":"order_complete"}' }] } });
        await advance(10);
        me.training = 'COMPLETED'; goodbye();
        await advance(3000);
    }, { provider: 'openai', training: 'IN_PROGRESS', allow: true, polling: true });
    check('closing when the order arrives: closes at once as order_submitted, no goodbye asked', S.hangAt !== null && S.hangAt < 1500 && S.reason === 'order_submitted' && S.asks === 0, 'hangAt=' + S.hangAt + ' reason=' + S.reason + ' asks=' + S.asks);

    // O — the employee asked to end the call: never held.
    const O = await run('gemini-employee-asked', async ({ ev, advance }) => {
        ev({ type: 'response.done', response: { id: 'r', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'e', arguments: '{"reason":"employee_asked"}' }] } });
        await advance(10); await advance(3000);
    }, GEM);
    check('gemini: a hang-up the employee asked for is not held', O.hangAt !== null && O.hangAt < 2000 && O.reason === 'employee_asked', 'hangAt=' + O.hangAt + ' reason=' + O.reason);

    // P — the same early end_call on an OpenAI call: unchanged, the line closes as before.
    const P = await run('openai-unchanged', async ({ ev, advance }) => {
        earlyBye(ev);
        await advance(10); await advance(3000);
    }, { provider: 'openai', training: 'IN_PROGRESS', allow: true, polling: true });
    check('openai: an early end_call ends the call exactly as before (no hold)', P.hangAt !== null && P.hangAt < 2000 && P.reason === 'order_complete' && !P.log.some((x) => x.what === 'poll'), 'hangAt=' + P.hangAt + ' reason=' + P.reason);

    // ---- Mutual goodbye (2026-12-09): after the customer's last words, nothing more is said ----
    const OAI = { provider: 'openai', training: 'IN_PROGRESS', allow: true, polling: true };
    const sayBye = (ev, id) => ev({ type: 'response.done', response: { id: id || 'bye', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: id || 'bye', arguments: '{"reason":"order_complete"}' }] } });

    // U — the reported loop (OpenAI): "Thank you, bye!" + end_call, then the employee says "Bye!" three times.
    const U = await run('mutual-bye-openai', async ({ ev, advance, employeeSays, replies, track }) => {
        ev({ type: 'response.created', response: { id: 'bye' } }); await advance(300); ev({ type: 'output_audio_buffer.started' });
        await advance(400); sayBye(ev);
        await advance(300);
        for (let k = 0; k < 3; k++) { await employeeSays(700, true); }
        await advance(200); ev({ type: 'output_audio_buffer.stopped' });
        await advance(3000);
        U_extra = replies(); U_mic = track.enabled;
    }, OAI);
    check('mutual goodbye (OpenAI): the employee\'s "Bye!" after the customer\'s goodbye gets NO further AI reply', U_extra === 0, 'extra replies=' + U_extra);
    check('…the microphone stops reaching the AI and the line closes right after the goodbye audio', U.hangAt !== null && U.hangAt <= 1000 + 2100 + 3 * 700 + 1000 && !U_mic && U.reason === 'order_complete', 'hangAt=' + U.hangAt + ' mic=' + U_mic + ' reason=' + U.reason);

    // V — order found, the goodbye asked, said; then the employee says "Bye!": nothing more.
    const V = await run('order-in-then-mutual-bye', async ({ ev, advance, goodbye, employeeSays, replies }) => {
        await advance(1500); goodbye();
        await advance(10); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'g1', status: 'completed', output: [{ type: 'message' }] } });
        await employeeSays(600, false);
        await advance(400); ev({ type: 'output_audio_buffer.stopped' });
        await advance(3000);
        V_extra = replies();
    });
    check('order in, goodbye said, the employee says "Bye!": one goodbye only, no reply, the line closes', V.asks === 1 && V_extra === 0 && V.hangAt !== null && V.reason === 'order_submitted', 'asks=' + V.asks + ' extra=' + V_extra + ' hangAt=' + V.hangAt);

    // W — the employee says goodbye first while the order is being found: the customer's answer IS its goodbye.
    const W = await run('employee-bye-first', async ({ ev, advance, goodbye, employeeSays, replies, me }) => {
        me.training = 'IN_PROGRESS';
        ev({ type: 'input_audio_buffer.speech_started' }); await advance(800);
        me.training = 'COMPLETED'; goodbye();                        // found while they say "…thank you, goodbye"
        await advance(1200); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(10); ev({ type: 'response.created', response: { id: 'a1' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'a1', status: 'completed', output: [{ type: 'message' }] } });
        await advance(200); await employeeSays(500, false);
        await advance(600); ev({ type: 'output_audio_buffer.stopped' });
        await advance(3000);
        W_extra = replies();
    }, { provider: 'openai', training: 'IN_PROGRESS', allow: true, polling: true });
    check('the employee says goodbye first: the customer answers ONCE (no extra goodbye asked), then the line closes', W.asks === 0 && W_extra === 0 && W.hangAt !== null && W.reason === 'order_submitted', 'asks=' + W.asks + ' extra=' + W_extra + ' hangAt=' + W.hangAt);

    // X — duplicate end_call events and repeated "done" events: one hang-up, one reason.
    const X = await run('duplicate-end-calls', async ({ ev, advance, log }) => {
        sayBye(ev, 'd1'); sayBye(ev, 'd1'); sayBye(ev, 'd2');
        await advance(10); await advance(3000);
        X_hangs = log.filter((x) => x.what === 'hangUp').length;
    }, OAI);
    check('duplicate end_call requests: exactly one hang-up', X_hangs === 1 && X.hangAt !== null, 'hangs=' + X_hangs);

    // Y — Gemini: a goodbye BEFORE the order is in is still held (the premature-ending safeguard), and the microphone stays on.
    const Y = await run('gemini-premature-still-held', async ({ ev, ticks, track }) => {
        earlyBye(ev);
        await ticks(3000);
        Y_mic = track.enabled;
    }, GEM);
    check('gemini: a goodbye before the order is in is still HELD (not the closing), microphone on', Y.hangAt === null && Y_mic === true, 'hangAt=' + Y.hangAt + ' mic=' + Y_mic);

    // Z — the prompt's "already said goodbye → hang up without speaking" (Gemini, held): no second goodbye is asked.
    const Z = await run('gemini-silent-hangup-after-bye', async ({ ev, ticks, advance, goodbye, me }) => {
        earlyBye(ev);                                                         // "Yes, that's right. Thanks, bye!" + end_call (held)
        await ticks(1000);
        ev({ type: 'input_audio_buffer.speech_started' }); await ticks(1000); ev({ type: 'input_audio_buffer.speech_stopped' }); // "Bye!"
        await advance(400);
        ev({ type: 'response.done', response: { id: 's1', status: 'completed', output: [{ type: 'function_call', name: 'end_call', call_id: 's1', arguments: '{"reason":"order_complete"}' }] } });
        await ticks(2000);
        me.training = 'COMPLETED'; goodbye();
        await advance(4000);
    }, GEM);
    check('gemini: goodbye said, the employee\'s "Bye!" answered by a SILENT hang-up: no second goodbye asked, the line closes', Z.asks === 0 && Z.hangAt !== null && Z.reason === 'order_submitted', 'asks=' + Z.asks + ' hangAt=' + Z.hangAt + ' reason=' + Z.reason);

    // AA — OpenAI: a silent hang-up before the order is in is the closing too (microphone off).
    const AA = await run('openai-silent-hangup', async ({ ev, advance, track }) => {
        ev({ type: 'response.done', response: { id: 'q', status: 'completed', output: [{ type: 'function_call', name: 'end_call', call_id: 'q', arguments: '{"reason":"order_complete"}' }] } });
        await advance(10); await advance(2000);
        AA_mic = track.enabled;
    }, OAI);
    check('openai: a silent hang-up after an earlier goodbye ends the call, microphone off', AA.hangAt !== null && AA_mic === false, 'hangAt=' + AA.hangAt + ' mic=' + AA_mic);

    // ---- Silence after "one moment" (2026-12-10): the employee is typing; the customer waits longer ----
    const quietAt = (log) => { const q = log.find((x) => x.what === 'send' && x.quiet); return q ? q.t - 1_000_000 : null; };
    const H1 = await run('silence-plain', async ({ c, ev, fullTicks }) => {
        c.connectedAt = 1_000_000;
        ev({ type: 'conversation.item.input_audio_transcription.completed', item_id: 'u1', transcript: 'Okay, got it.' });
        await fullTicks(40000);
    }, OAI);
    check('silence without a "hold on": "are you still there?" after the usual 25 s', quietAt(H1.log) !== null && quietAt(H1.log) >= 25000 && quietAt(H1.log) <= 27000, 'asked at ' + quietAt(H1.log));
    const H2 = await run('silence-after-hold-on', async ({ c, ev, fullTicks }) => {
        c.connectedAt = 1_000_000;
        ev({ type: 'conversation.item.input_audio_transcription.completed', item_id: 'u2', transcript: 'Okay, one moment please, let me find that.' });
        await fullTicks(70000);
    }, OAI);
    check('after "one moment, let me find that": no check-in at 25 s — it waits the longer 60 s', quietAt(H2.log) !== null && quietAt(H2.log) >= 60000 && quietAt(H2.log) <= 62000 && H2.hangAt === null, 'asked at ' + quietAt(H2.log) + ' hangAt=' + H2.hangAt);
    const H3 = await run('hold-on-then-question', async ({ c, ev, fullTicks }) => {
        c.connectedAt = 1_000_000;
        ev({ type: 'conversation.item.input_audio_transcription.completed', item_id: 'u3', transcript: 'Hold on.' });
        ev({ type: 'conversation.item.input_audio_transcription.completed', item_id: 'u4', transcript: 'What size would you like?' });
        await fullTicks(30000);
    }, OAI);
    check('their next words decide again: a question after "hold on" brings back the usual 25 s', quietAt(H3.log) !== null && quietAt(H3.log) <= 27000, 'asked at ' + quietAt(H3.log));

    const failed = results.filter((r) => !r.ok).length;
    console.log(failed ? failed + ' FAILED' : 'ALL PASS ' + results.length);
    process.exit(failed ? 1 : 0);
})();
