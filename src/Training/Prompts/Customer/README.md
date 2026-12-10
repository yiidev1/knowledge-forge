# AI customer instructions — one set per voice provider

AI Order Training's AI customer can be voiced by **OpenAI Realtime** (the default) or **Google Gemini Live**. Each
provider has its own instructions, in plain-text files you can edit without touching any PHP:

| File | Used by | What it is |
|---|---|---|
| `openai/system.md` | OpenAI only | The customer's system instructions (`session.instructions`) |
| `openai/end_call.md` | OpenAI only | The `end_call` tool description |
| `openai/end_call_refused.md` | OpenAI only | What the customer is told, as `end_call`'s result, when the application asks it to check before hanging up (its next request is final) |
| `gemini/system.md` | Gemini only | The customer's system instructions (`systemInstruction`), plus section 8 (phone-system notes, `check_read_back`) |
| `gemini/end_call.md` | Gemini only | The `end_call` tool description |
| `gemini/end_call_refused.md` | Gemini only | The same check, heard as a `[Phone system: …]` note (Gemini's `end_call` is never answered) |
| `gemini/wait_for_typing.md` | Gemini only | The `wait_for_typing` tool description (`BLOCKING`): the delivery address in parts, with the employee's typing time between them. OpenAI has no such tool — on live calls it made OpenAI talk *about* the address instead of saying it — and paces the address with its instructions |

Each provider reads **only its own folder**. Change `gemini/system.md` and OpenAI is told exactly what it was told
before, and the other way round. `CustomerPromptTest::testEditingOneProviderLeavesTheOtherUntouched` checks that.

## What is shared and what is not

- **Shared, in PHP:** the customer's order — the facts block between `<<<ORDER FACTS` and `ORDER FACTS>>>` (order type,
  name, phone, address, payment, note, and each item with its own choices). `src/Training/Application/Prompt/CustomerFacts.php`
  builds it from the attempt's scenario. It replaces `{{ORDER_FACTS}}`, which must appear **exactly once** in each
  `system.md`. When the order has no name, phone, address or payment, the facts line says so and gives the approved
  answer. That behaviour is the same for both providers.
- **Per provider, in these files:** everything about how the customer behaves — tone, pace, what to say when, read-back,
  privacy, the end of the call.
- **Per provider, in configuration** (not in these files):
  - **OpenAI:** turn detection is `AI_TRAINING_TURN_DETECTION` (`semantic_high` default, `semantic_medium`,
    `server_vad`). Noise reduction is always `near_field`.
  - **Gemini:** voice activity detection is `AI_TRAINING_GEMINI_START_SENSITIVITY`, `…_END_SENSITIVITY` and
    `…_SILENCE_MS`. When these are empty, Gemini's default is used. Thinking is `AI_TRAINING_GEMINI_THINKING_LEVEL`.
  - **Both, in the panel:** the silence before "are you still there?" is `AI_TRAINING_SILENCE_ASK_SECONDS`. After the
    employee says "one moment" or similar, it is `AI_TRAINING_SILENCE_WAIT_SECONDS`. The typing time the Gemini customer
    leaves after each part of a delivery address is `AI_TRAINING_TYPING_PAUSE_MS` (3000 by default; 0 = none).
- **Both, in the application (not in these files):** when the AI customer asks to hang up, the server allows it at
  once if the Practice Order is in, or if the employee has wrapped up and the customer has said every item; otherwise
  the customer gets ONE check (its provider's `end_call_refused.md`) and its next request is final
  (`SessionController::tool`, `EndCallContext`).
- **Gemini's `check_read_back` tool description** lives with its code: `src/Training/Application/Session/ReadBackCheck.php`.

## Editing a file

1. Edit the text below the leading `<!-- … -->` comment. The comment is for people. It is stripped before sending,
   so it costs no tokens.
2. **Raise the `Version:` line** in that comment, for example `openai-customer-2026-12-10.1` → `…-2026-12-12.1`.
   Every call saves the version it was given (`ai_training_attempts.state_json.prompts`, by call number), so results
   can be compared across versions.
3. Keep `{{ORDER_FACTS}}` exactly once. Never put a real customer's name, phone or address in an example: the facts
   block is the only place they belong.
4. Keep the business rules unless you mean to change them. These are the five private details, one item per turn,
   read-back corrections, no prices, and the ending. `tests/Unit/Training/CustomerInstructionsTest.php` checks them in
   **both** files.

A file that is missing, empty, or has no placeholder stops the call with a clear error. It never falls back to the
other provider's text.

## Testing a change (no paid calls)

```bash
vendor/bin/codecept run Unit Training/CustomerInstructionsTest   # the business rules, in both files
vendor/bin/codecept run Unit Training/CustomerPromptTest         # loading, versions, independence
vendor/bin/codecept run Unit Training/VoiceProvidersTest         # each provider sends its own file
```

The browser test against the local Gemini stand-in (`tests/E2E/ai-training-gemini.js`) checks that the locked
Gemini session carries Gemini's file. How the model behaves on a real call can only be judged on a live call, which
is paid and needs the owner's approval.

## Known issue (Gemini)

The Gemini customer can skip an item's special instruction it was not asked about (for example "well done") and say
a size together with the item name; the read-back check makes it correct the order at the read-back. Prompt changes
alone did not fix it (live test 2026-12-10). Details and options: `docs/finalProjectFlow.md` §4.18, "Known
limitation — Gemini special-instruction accuracy".
