/*
 * AI Order Training — how the floating panel ENDS a call after the order was placed during the conversation, checked
 * on the panel's own functions (extracted by name from assets/ai-training/call-panel.js) with a simulated clock and
 * voice-engine events. No browser, no server, no network, no paid call.
 *
 * The cases come from real calls (2026-12-08): the employee started talking just as the customer's goodbye was asked
 * (the panel used to hang up mid-sentence), and the customer once "answered" with end_call alone (a silent hang-up).
 * Also: one goodbye only, a goodbye talked over near its end counts, the line is always released. And (2026-12-09,
 * Google Gemini only): a hang-up asked for before the order was submitted is held until the order arrives or a quiet
 * spell passes; OpenAI calls are unchanged. (Those cases have the SERVER allow the hang-up — a Practice Order is
 * already in but the panel has not seen it yet.)
 *
 * 2026-12-10, both providers: a hang-up that does not fit the conversation (no wrap-up by the employee, or the order
 * not said yet — a training call ended on an early "Bye, thank you") gets ONE check: the line stays open, the customer
 * is asked once per employee turn, and its next request before the employee speaks again is final (`checked`), so an
 * employee who insists is never kept on the line. And the delivery address in parts: after each part
 * (wait_for_typing) the page gives the employee typing time before the customer goes on.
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
const names = ['goodbye', 'askGoodbye', 'goodbyeProgress', 'maybeEnd', 'onEvent', 'tool', 'activity', 'isGemini', 'refuseEnd', 'typingPause', 'endContext', 'pendingWords', 'holdCheck', 'closing', 'tick', 'holdOn'];
const REFUSAL = 'The call is still connected: your order has not been placed yet, so do not say goodbye again.';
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
        send: (me, ev) => {
            let output = null;
            if (ev.item && ev.item.type === 'function_call_output') { try { output = JSON.parse(ev.item.output); } catch (x) { output = null; } }
            log.push({ t: now, what: 'send', type: ev.type, goodbye: !!(ev.response && /placed your order|Your order is in\. Your whole reply is a short goodbye/.test(ev.response.instructions || '')), quiet: !!(ev.response && /gone quiet/.test(ev.response.instructions || '')), instructions: (ev.response && ev.response.instructions) || '', bare: ev.type === 'response.create' && !ev.response, callId: ev.item && ev.item.call_id, output });
        },
        hangUp: (me, msg, reason) => { if (!me.call) return; log.push({ t: now, what: 'hangUp', reason }); me.call = null; },
        setState: () => {}, bubble: () => {}, line: () => {}, drop: () => {}, completedView: () => log.push({ t: now, what: 'completedView' }),
        // The server (SessionController::tool): allowed when configured so, or when the request answers a check.
        request: (url, method, body) => { log.push({ t: now, what: 'request', name: body.name, checked: body.checked, said: body.said, heard: body.heard }); const allow = !!opts.allow || body.checked === '1'; return Promise.resolve(opts.fail ? { ok: false, data: {} } : { ok: true, data: { allow, output: allow ? { ok: true } : { ok: false, call_continues: true, message: REFUSAL } } }); },
        poll: () => { log.push({ t: now, what: 'poll' }); return Promise.resolve(); },
    };
    vm.createContext(ctx);
    vm.runInContext(code + '\nthis.api = { goodbye, onEvent, holdCheck, tick };', ctx);
    const track = { enabled: true };
    const me = { call: { transcript: [], slots: {}, lastActivity: now, aiSpeaking: false, userSpeaking: false, responding: false, mic: { getAudioTracks: () => [track] } }, training: opts.training || 'COMPLETED', session: { urls: { tool: '/tool' }, provider: opts.provider ? { id: opts.provider } : undefined, limits: { maxCallSeconds: 600, silenceAskSeconds: 25, silenceEndSeconds: 20, silenceWaitSeconds: 60, typingPauseMs: opts.typingPauseMs === undefined ? 3000 : opts.typingPauseMs } }, polling: opts.polling ? 1 : null, token: 't', ui: { timer: {} } };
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

    // ---- A hang-up the server does not allow yet is held (first Gemini-only, 2026-12-09; the server's check since 12-10) ----
    // GA — the server allows it (the employee wrapped up, the order was said): the call ends after the goodbye, for Gemini
    // as for OpenAI — no Gemini-only hold any more (live round 4: the hold kept a finished Gemini call open).
    const GA = await run('gemini-allowed-ends', async ({ ev, advance }) => {
        ev({ type: 'response.done', response: { id: 'ga', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'ga', arguments: '{"reason":"order_complete"}' }] } });
        await advance(10); await advance(3000);
    }, { provider: 'gemini', training: 'IN_PROGRESS', allow: true, polling: true });
    check('gemini: a hang-up the server allows ends the call after the goodbye (no Gemini-only hold)', GA.hangAt !== null && GA.hangAt < 2000 && GA.reason === 'order_complete', 'hangAt=' + GA.hangAt + ' reason=' + GA.reason);

    // RW — the employee's latest words are still being transcribed: the request waits for them (at most 3 s).
    let RW_early;
    const RW = await run('waits-for-words', async ({ c, ev, advance, log }) => {
        c.transcript.push({ role: 'customer', text: 'Two egg rolls, please.' }, { role: 'agent', text: '' });
        ev({ type: 'response.done', response: { id: 'rw', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'rw', arguments: '{"reason":"order_complete"}' }] } });
        await advance(1000);
        RW_early = log.filter((x) => x.what === 'request').length;
        c.transcript[1].text = 'Okay, it will be ready in twenty minutes, bye!';
        await advance(400);
    }, { provider: 'openai', training: 'IN_PROGRESS', allow: false, polling: true });
    const RW_req = RW.log.find((x) => x.what === 'request') || {};
    check('the hang-up request waits for the employee\'s words still being transcribed, then carries them', RW_early === 0 && RW_req.heard === 'Okay, it will be ready in twenty minutes, bye!', 'early=' + RW_early + ' heard=' + RW_req.heard);
    const RW2 = await run('waits-at-most-3s', async ({ c, ev, advance, log }) => {
        c.transcript.push({ role: 'agent', text: '' });
        ev({ type: 'response.done', response: { id: 'rw', status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: 'rw', arguments: '{"reason":"order_complete"}' }] } });
        await advance(2900);
        RW_early = log.filter((x) => x.what === 'request').length;
        await advance(400);
    }, { provider: 'openai', training: 'IN_PROGRESS', allow: false, polling: true });
    check('…but never more than 3 s (a transcript that never comes does not hold the hang-up)', RW_early === 0 && RW2.log.filter((x) => x.what === 'request').length === 1, 'early=' + RW_early);

    const GEM = { provider: 'gemini', training: 'IN_PROGRESS', allow: true, polling: true };
    // Since 2026-12-10 a held hang-up comes from the server's check (allow:false), for both providers.
    const GEM_NO_EARLY = { provider: 'gemini', training: 'IN_PROGRESS', allow: false, polling: true };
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
    }, GEM_NO_EARLY);
    check('gemini: an end_call before the order is submitted does NOT hang up', !K_early);
    check('gemini: once the order arrives, the customer\'s answer closes the line — no extra goodbye request', K.hangAt !== null && K.asks === 0 && K.reason === 'order_submitted', 'asks=' + K.asks + ' hangAt=' + K.hangAt + ' reason=' + K.reason);
    check('gemini: the order is checked for at once and every 2 s while the hang-up is held', K.log.filter((x) => x.what === 'poll').length >= 3, 'polls=' + K.log.filter((x) => x.what === 'poll').length);

    // L — the customer's goodbye was the last word and the order turns up: no second goodbye, the line closes.
    const L = await run('gemini-held-bye-last', async ({ ev, ticks, advance, goodbye, me }) => {
        earlyBye(ev);
        await ticks(4000);
        me.training = 'COMPLETED'; goodbye();
        await advance(5000);
    }, GEM_NO_EARLY);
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
    }, GEM_NO_EARLY);
    check('gemini: the order found as the employee starts talking: they are not cut off; the line closes after the customer\'s answer, no extra goodbye', !R_during && R.hangAt !== null && R.hangAt > 3000 + 800 + 3500 + 1900 && R.asks === 0 && R.reason === 'order_submitted', 'hangAt=' + R.hangAt + ' asks=' + R.asks + ' reason=' + R.reason);

    // M — held, and the employee never says anything again (typing the order): the ordinary silence rule bounds it —
    // "are you still there?" after 25 s, the hang-up 20 s later. Never a quick release (live test 2026-12-10: a 10 s
    // release hung up on an employee who was submitting the order), never open forever.
    const M = await run('gemini-held-quiet', async ({ c, ev, fullTicks, log }) => {
        c.connectedAt = 1_000_000;
        earlyBye(ev);
        await fullTicks(50000);
        M_ask = (log.find((x) => x.what === 'send' && x.quiet) || {}).t;
    }, GEM_NO_EARLY);
    check('gemini: held with nobody talking: "are you still there?" after 25 s, the hang-up 20 s later (silence)', M_ask !== undefined && M_ask - 1_000_000 >= 25000 && M_ask - 1_000_000 <= 27000 && M.hangAt !== null && M.hangAt >= 45000 && M.hangAt <= 47500 && M.reason === 'silence', 'ask=' + (M_ask - 1_000_000) + ' hangAt=' + M.hangAt + ' reason=' + M.reason);

    // N — held; the employee speaks, then goes quiet: the same rule, counted from the employee's words.
    const N = await run('gemini-held-employee-quiet', async ({ c, ev, fullTicks }) => {
        c.connectedAt = 1_000_000;
        earlyBye(ev);
        await fullTicks(2000);
        ev({ type: 'input_audio_buffer.speech_started' }); await fullTicks(2000); ev({ type: 'input_audio_buffer.speech_stopped' });
        await fullTicks(52000);
    }, GEM_NO_EARLY);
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
    }, GEM_NO_EARLY);
    check('gemini: a goodbye before the order is in is still HELD (not the closing), microphone on', Y.hangAt === null && Y_mic === true, 'hangAt=' + Y.hangAt + ' mic=' + Y_mic);

    // Z — the prompt's "already said goodbye → hang up without speaking" (Gemini, held): no second goodbye is asked.
    const Z = await run('gemini-silent-hangup-after-bye', async ({ ev, ticks, advance, goodbye, me }) => {
        earlyBye(ev);                                                         // "Yes, that's right. Thanks, bye!" + end_call (held)
        await ticks(1000); await advance(200);
        ev({ type: 'input_audio_buffer.speech_started' }); await ticks(1000); ev({ type: 'input_audio_buffer.speech_stopped' }); // "Bye!"
        await advance(400);
        ev({ type: 'response.done', response: { id: 's1', status: 'completed', output: [{ type: 'function_call', name: 'end_call', call_id: 's1', arguments: '{"reason":"order_complete"}' }] } });
        await ticks(2000);
        me.training = 'COMPLETED'; goodbye();
        await advance(4000);
    }, GEM_NO_EARLY);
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


    // ---- 2026-12-10: the server REFUSES the AI's hang-up until the Practice Order is submitted (both providers) ----
    const repairs = (log) => log.filter((x) => x.what === 'send' && x.type === 'response.create' && (x.bare || x.instructions === REFUSAL));
    const OAI_NO = { provider: 'openai', training: 'IN_PROGRESS', allow: false, polling: true };
    const GEM_NO = { provider: 'gemini', training: 'IN_PROGRESS', allow: false, polling: true };
    const byeNow = (ev, id, reason) => ev({ type: 'response.done', response: { id, status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'end_call', call_id: id, arguments: '{"reason":"' + (reason || 'order_complete') + '"}' }] } });

    // RA — the reported call (OpenAI): "Hello" … the employee's "Anything else?" and "Bye, thank you" before any order;
    // the customer answers "Bye, thank you" + end_call (employee_asked). The line stays open, the microphone on; the
    // refusal goes back as end_call's result and the customer is asked ONCE to answer it ("Wait, I haven't…").
    let RA_mic;
    const RA = await run('refused-openai', async ({ ev, advance, ticks, track }) => {
        ev({ type: 'input_audio_buffer.speech_started' }); await advance(1200); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(300); byeNow(ev, 'b1', 'employee_asked');
        await ticks(6000);
        RA_mic = track.enabled;
    }, OAI_NO);
    const RA_out = RA.log.filter((x) => x.what === 'send' && x.type === 'conversation.item.create' && x.callId === 'b1');
    check('refused (OpenAI): an AI hang-up before the Practice Order is submitted does NOT end the call; the microphone stays on', RA.hangAt === null && RA_mic === true, 'hangAt=' + RA.hangAt + ' mic=' + RA_mic);
    check('…the server\'s refusal goes back as end_call\'s result, and ONE plain reply is asked for (the customer says it still has its order)', RA_out.length === 1 && RA_out[0].output && RA_out[0].output.message === REFUSAL && repairs(RA.log).length === 1 && repairs(RA.log)[0].bare, JSON.stringify(RA_out.map((x) => x.output)) + ' repairs=' + repairs(RA.log).length);
    check('…and the order is looked for at once and every 2 s while the line is held', RA.log.filter((x) => x.what === 'poll').length >= 3, 'polls=' + RA.log.filter((x) => x.what === 'poll').length);

    // RB — the check is asked once; the customer's answer to it is FINAL: it hangs up again before the employee says
    // anything (they insisted / said they must go) → the call ends, after one extra reply at most — no loop.
    const RB = await run('checked-then-final', async ({ ev, advance }) => {
        byeNow(ev, 'b1', 'employee_asked'); await advance(50);
        await advance(1500);
        ev({ type: 'response.done', response: { id: 'b2', status: 'completed', output: [{ type: 'function_call', name: 'end_call', call_id: 'b2', arguments: '{"reason":"employee_asked"}' }] } });
        await advance(50); await advance(3000);
    }, OAI_NO);
    const RB_req = RB.log.filter((x) => x.what === 'request');
    check('checked once, then the customer\'s next hang-up is final: the call ends (employee_asked) — one extra reply, no loop', RB.hangAt !== null && RB.reason === 'employee_asked' && repairs(RB.log).length === 1 && RB_req.length === 2 && RB_req[0].checked === '' && RB_req[1].checked === '1', 'hangAt=' + RB.hangAt + ' reason=' + RB.reason + ' repairs=' + repairs(RB.log).length + ' checked=' + RB_req.map((x) => x.checked).join(','));

    // RB2 — the employee speaks again after the check (the customer goes on ordering): a later hang-up is judged afresh.
    const RB2 = await run('checked-then-talk', async ({ ev, advance }) => {
        byeNow(ev, 'b1'); await advance(50); await advance(500);
        ev({ type: 'input_audio_buffer.speech_started' }); await advance(800); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(300); byeNow(ev, 'b2'); await advance(50); await advance(500);
    }, OAI_NO);
    check('after the employee speaks again, a new hang-up gets a new check (not final yet) — one reply per employee turn', RB2.hangAt === null && repairs(RB2.log).length === 2 && RB2.log.filter((x) => x.what === 'request').every((x) => x.checked === ''), 'repairs=' + repairs(RB2.log).length + ' hangAt=' + RB2.hangAt);

    // RB3 — the request carries the conversation the server judges: the customer's words and the employee's latest.
    const RB3 = await run('end-context', async ({ c, ev, advance }) => {
        c.transcript.push({ role: 'customer', text: 'Hi, can I get the spare ribs?' }, { role: 'agent', text: 'Sure. Anything else?' }, { role: 'customer', text: 'No, that is all.' }, { role: 'agent', text: 'Okay, ready in 20 minutes, bye!' }, { role: 'agent', text: '' });
        byeNow(ev, 'b1'); await advance(3200);
    }, OAI_NO);
    const RB3_req = RB3.log.find((x) => x.what === 'request') || {};
    check('the hang-up request carries what the customer said and the employee\'s latest words (filled lines only)', RB3_req.said === JSON.stringify(['Hi, can I get the spare ribs?', 'No, that is all.']) && RB3_req.heard === 'Okay, ready in 20 minutes, bye!', JSON.stringify(RB3_req));

    // RC — Gemini: end_call is never answered (voice.js); the refusal is heard as ONE phone-system note, in Gemini's
    // own words from the server (end_call_refused.md).
    const RC = await run('refused-gemini', async ({ ev, advance, ticks }) => {
        byeNow(ev, 'g1', 'employee_asked'); await advance(50);
        byeNow(ev, 'g2'); await ticks(3000);
    }, GEM_NO);
    const RC_notes = RC.log.filter((x) => x.what === 'send' && x.type === 'response.create' && x.instructions === REFUSAL);
    check('checked (Gemini): ONE phone-system note with the server\'s words, and the customer\'s next request is final — the call ends', RC.hangAt !== null && RC_notes.length === 1 && repairs(RC.log).length === 1, 'hangAt=' + RC.hangAt + ' notes=' + RC_notes.length);

    // RD — refused, then the trainee submits the order with nobody talking: the line closes as an order placed — no
    // second goodbye (the customer's goodbye was its last word).
    const RD = await run('refused-then-order-quiet', async ({ ev, advance, ticks, goodbye, me }) => {
        byeNow(ev, 'b1'); await ticks(4000);
        me.training = 'COMPLETED'; goodbye();
        await advance(5000);
    }, OAI_NO);
    check('refused, then the order arrives in silence: the line closes as order_submitted, no second goodbye asked', RD.hangAt !== null && RD.asks === 0 && RD.reason === 'order_submitted', 'asks=' + RD.asks + ' hangAt=' + RD.hangAt + ' reason=' + RD.reason);

    // RE — refused, the conversation goes on (the employee speaks last), then the order arrives: ONE goodbye is asked.
    const RE = await run('refused-then-talk-then-order', async ({ ev, advance, ticks, goodbye, me }) => {
        byeNow(ev, 'b1'); await ticks(2000);
        ev({ type: 'input_audio_buffer.speech_started' }); await ticks(2000); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(200);
        me.training = 'COMPLETED'; goodbye();
        await advance(3000); ev({ type: 'response.created', response: { id: 'g1' } });
        await advance(500); ev({ type: 'output_audio_buffer.started' });
        await advance(300); ev({ type: 'response.done', response: { id: 'g1', status: 'completed', output: [{ type: 'message' }] } });
        await advance(1200); ev({ type: 'output_audio_buffer.stopped' });
        await advance(4000);
    }, OAI_NO);
    check('refused, the employee speaks, then the order arrives: one goodbye, then the line closes as order_submitted', RE.hangAt !== null && RE.asks === 1 && RE.reason === 'order_submitted', 'asks=' + RE.asks + ' hangAt=' + RE.hangAt + ' reason=' + RE.reason);

    // RF — the hang-up request itself fails (network / server): the call is NOT ended and nothing is asked of the AI.
    const RF = await run('refused-request-failed', async ({ ev, ticks }) => {
        byeNow(ev, 'b1'); await ticks(3000);
    }, { provider: 'openai', training: 'IN_PROGRESS', fail: true, polling: true });
    check('a failed hang-up request before the order: the call goes on, held silently (no reply asked)', RF.hangAt === null && repairs(RF.log).length === 0, 'hangAt=' + RF.hangAt + ' repairs=' + repairs(RF.log).length);

    // RG — a refused hold never keeps a call open for ever: the ordinary silence rule (25 s, then 20 s) ends it.
    let RG_ask;
    const RG = await run('refused-silence', async ({ c, ev, fullTicks, log }) => {
        c.connectedAt = 1_000_000;
        byeNow(ev, 'b1');
        await fullTicks(50000);
        RG_ask = (log.find((x) => x.what === 'send' && x.quiet) || {}).t;
    }, GEM_NO);
    check('refused and nobody talks: "are you still there?" after 25 s, the silence hang-up 20 s later', RG_ask !== undefined && RG_ask - 1_000_000 >= 25000 && RG_ask - 1_000_000 <= 27000 && RG.hangAt !== null && RG.hangAt >= 45000 && RG.hangAt <= 47500 && RG.reason === 'silence', 'ask=' + (RG_ask - 1_000_000) + ' hangAt=' + RG.hangAt + ' reason=' + RG.reason);

    // RH — …nor past the time limit.
    const RH = await run('refused-time-limit', async ({ c, me, ev, fullTicks }) => {
        c.connectedAt = 1_000_000 - 598000;
        byeNow(ev, 'b1');
        await fullTicks(4000);
    }, OAI_NO);
    check('refused: the call still ends at the time limit', RH.hangAt !== null && RH.reason === 'time_limit', 'hangAt=' + RH.hangAt + ' reason=' + RH.reason);

    // ---- The delivery address in parts: typing time after each part (wait_for_typing, both providers) ----
    const typingOut = (log) => log.filter((x) => x.what === 'send' && x.type === 'conversation.item.create' && x.output && 'go_on' in x.output);
    const part = (ev, id) => ev({ type: 'response.done', response: { id, status: 'completed', output: [{ type: 'message' }, { type: 'function_call', name: 'wait_for_typing', call_id: id, arguments: '{}' }] } });
    // The customer says "61 Test Avenue" (1.5 s of audio) and calls wait_for_typing.
    const speakPart = async (ev, advance, id) => {
        ev({ type: 'response.created', response: { id } }); await advance(200); ev({ type: 'output_audio_buffer.started' });
        await advance(300); part(ev, id);
        await advance(1200); ev({ type: 'output_audio_buffer.stopped' });
    };

    // TA — OpenAI: nothing until the part has been heard AND the line has been quiet for the typing time (3 s); then the
    // call is answered "go on" and the next part is asked for. No server request, no "one moment" needed.
    let TA_early;
    const TA = await run('typing-openai', async ({ ev, advance, log }) => {
        await speakPart(ev, advance, 'p1');
        await advance(2800);
        TA_early = typingOut(log).length;
        await advance(500);
    }, OAI_NO);
    const TA_out = typingOut(TA.log);
    const TA_next = TA.log.filter((x) => x.what === 'send' && x.bare);
    check('typing (OpenAI): after an address part the customer waits — nothing is sent before 3 s of quiet', TA_early === 0, 'early=' + TA_early);
    check('…then the call is answered "go on" and the next part is asked for, once — no server request', TA_out.length === 1 && TA_out[0].output.go_on === true && TA_out[0].callId === 'p1' && TA_next.length === 1 && TA_out[0].t - 1_000_000 >= 200 + 300 + 1200 + 3000 && !TA.log.some((x) => x.what === 'request'), JSON.stringify(TA_out.map((x) => [x.t - 1_000_000, x.output.go_on])) + ' next=' + TA_next.length);

    // TB — OpenAI: the employee speaks 1 s into the pause ("Sorry, the street again?"): answered "don't go on" at
    // once; the customer answers THEM (their own reply), never the next part over them.
    const TB = await run('typing-employee-speaks', async ({ ev, advance }) => {
        await speakPart(ev, advance, 'p1');
        await advance(1000);
        ev({ type: 'input_audio_buffer.speech_started' }); await advance(1500); ev({ type: 'input_audio_buffer.speech_stopped' });
        await advance(5000);
    }, OAI_NO);
    const TB_out = typingOut(TB.log);
    check('typing: the employee speaks during the pause — answered "do not go on" at once, and no next part is asked for', TB_out.length === 1 && TB_out[0].output.go_on === false && TB_out[0].t - 1_000_000 === 200 + 300 + 1200 + 1000 && !TB.log.some((x) => x.what === 'send' && x.bare), JSON.stringify(TB_out.map((x) => [x.t - 1_000_000, x.output.go_on])));

    // TC — Gemini: the tool is BLOCKING — its answer alone lets the customer go on (no extra reply is asked for).
    const TC = await run('typing-gemini', async ({ ev, advance }) => {
        await speakPart(ev, advance, 'p1');
        await advance(3500);
    }, GEM_NO);
    const TC_out = typingOut(TC.log);
    check('typing (Gemini): answered "go on" after the typing time, with no extra prompt (BLOCKING continues by itself)', TC_out.length === 1 && TC_out[0].output.go_on === true && !TC.log.some((x) => x.what === 'send' && x.type === 'response.create'), JSON.stringify(TC_out.map((x) => x.output)));

    // TD — the typing time is a setting: 0 = the next part follows as soon as this one has been heard.
    const TD = await run('typing-zero', async ({ ev, advance }) => {
        await speakPart(ev, advance, 'p1');
        await advance(400);
    }, { provider: 'openai', training: 'IN_PROGRESS', polling: true, typingPauseMs: 0 });
    const TD_out = typingOut(TD.log);
    check('typing time 0: the next part is asked for as soon as the part has been heard', TD_out.length === 1 && TD_out[0].output.go_on === true && TD_out[0].t - 1_000_000 <= 200 + 300 + 1200 + 300, JSON.stringify(TD_out.map((x) => x.t - 1_000_000)));

    // TE — the call ends during the pause (Hang up): nothing is sent afterwards.
    const TE = await run('typing-hang-up', async ({ ev, advance, me }) => {
        await speakPart(ev, advance, 'p1');
        await advance(500);
        me.call = null;
        await advance(5000);
    }, OAI_NO);
    check('the call ends during a typing pause: nothing more is sent', typingOut(TE.log).length === 0, 'sent=' + typingOut(TE.log).length);

    // TF — the line starts closing during a pause (the order arrived): no more of the address is asked for; OpenAI's
    // call is closed with "do not go on", Gemini's is left for the next prompt to drop (an answer would make it talk on).
    const TF = await run('typing-ending-openai', async ({ ev, advance, goodbye, me }) => {
        await speakPart(ev, advance, 'p1');
        me.training = 'COMPLETED'; goodbye();
        await advance(400);
    }, OAI_NO);
    const TG = await run('typing-ending-gemini', async ({ ev, advance, goodbye, me }) => {
        await speakPart(ev, advance, 'p1');
        me.training = 'COMPLETED'; goodbye();
        await advance(400);
    }, GEM_NO);
    check('the call is ending during a pause: OpenAI is told "do not go on", Gemini is not answered, no next part either way', typingOut(TF.log).length === 1 && typingOut(TF.log)[0].output.go_on === false && typingOut(TG.log).length === 0, 'openai=' + JSON.stringify(typingOut(TF.log).map((x) => x.output.go_on)) + ' gemini=' + typingOut(TG.log).length);

    const failed = results.filter((r) => !r.ok).length;
    console.log(failed ? failed + ' FAILED' : 'ALL PASS ' + results.length);
    process.exit(failed ? 1 : 0);
})();
