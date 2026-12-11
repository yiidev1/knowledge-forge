<?php

declare(strict_types=1);

namespace App;

use RuntimeException;

use function array_key_exists;
use function in_array;
use function is_numeric;
use function sprintf;
use function trim;

/**
 * Single, validated entry point for every environment variable the application understands.
 *
 * Rules enforced here:
 *
 * - Values are read once, coerced to a declared type and range, and cached. Malformed input fails
 *   immediately and loudly instead of silently degrading to a default.
 * - Unknown keys are a programming error, not a runtime lookup miss.
 * - Secret values never appear in {@see fingerprint()}; they are represented by a short digest so two
 *   tiers can be compared for equality without either of them printing the secret.
 *
 * Business services never touch this class. It is read by `config/*` only, which builds typed readonly
 * parameter objects that are injected downstream.
 *
 * @psalm-type SpecEntry = array{
 *     type: 'bool'|'enum'|'float'|'int'|'string',
 *     default: bool|float|int|string|null,
 *     secret?: bool,
 *     min?: float|int,
 *     max?: float|int,
 *     values?: non-empty-list<string>,
 * }
 */
final class Environment
{
    public const DEV = 'dev';
    public const TEST = 'test';
    public const PROD = 'prod';

    public const ENVIRONMENTS = [
        self::DEV,
        self::TEST,
        self::PROD,
    ];

    /**
     * Declarative description of every supported variable.
     *
     * `default: null` on a string means "no usable default": the value stays an empty string until the
     * operator supplies one, and the parameter object that consumes it raises a configuration error.
     * That keeps `prepare()` safe to call in tests and CLI contexts that never touch the subsystem.
     *
     * @psalm-var array<string, SpecEntry>
     */
    private const SPEC = [
        // Application.
        'APP_ENV' => ['type' => 'enum', 'default' => self::PROD, 'values' => self::ENVIRONMENTS],
        'APP_DEBUG' => ['type' => 'bool', 'default' => false],
        'APP_C3' => ['type' => 'bool', 'default' => false],
        // The one application timezone for business/scheduling/display decisions. Database timestamps stay UTC;
        // this only governs the daily-sync wall-clock (02:00/03:00), the NY calendar date used for daily
        // idempotency, and user-facing time formatting. A named IANA zone so DST is handled automatically.
        'APP_TIMEZONE' => ['type' => 'string', 'default' => 'America/New_York'],
        // URL prefix the application is served under when it does not own the domain root, e.g.
        // `/knowledge-forge` behind `https://example.com/knowledge-forge/`. Empty means domain root.
        'APP_BASE_PATH' => ['type' => 'string', 'default' => ''],
        'APP_HOST_PATH' => ['type' => 'string', 'default' => ''],

        // Authentication.
        'AUTH_MAX_LOGIN_ATTEMPTS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100],
        'AUTH_LOGIN_WINDOW_MINUTES' => ['type' => 'int', 'default' => 15, 'min' => 1, 'max' => 1440],
        'AUTH_LOGIN_LOCKOUT_MINUTES' => ['type' => 'int', 'default' => 15, 'min' => 1, 'max' => 1440],
        // User Management: the longest an administrator may act as an Order58 user before the session ends.
        'AUTH_IMPERSONATION_MAX_MINUTES' => ['type' => 'int', 'default' => 60, 'min' => 1, 'max' => 480],

        // Database.
        'DB_HOST' => ['type' => 'string', 'default' => '127.0.0.1'],
        'DB_PORT' => ['type' => 'int', 'default' => 3306, 'min' => 1, 'max' => 65535],
        // When set, the connection goes over this unix socket and DB_HOST/DB_PORT are ignored. Many
        // Ubuntu MySQL installs listen on a socket only, and a socket also avoids the loopback TCP
        // round trip entirely.
        'DB_SOCKET' => ['type' => 'string', 'default' => ''],
        'DB_NAME' => ['type' => 'string', 'default' => 'knowledge_forge_db'],
        'DB_USER' => ['type' => 'string', 'default' => ''],
        'DB_PASSWORD' => ['type' => 'string', 'default' => '', 'secret' => true],
        'DB_CHARSET' => ['type' => 'string', 'default' => 'utf8mb4'],

        // OpenAI credentials and models. Models have no default on purpose: an identifier the account
        // cannot access fails at runtime, and guessing one is worse than refusing to start.
        'OPENAI_API_KEY' => ['type' => 'string', 'default' => '', 'secret' => true],
        // Optional, and deliberately separate from OPENAI_API_KEY: organization reporting endpoints need
        // an admin-scoped key, and a project key must never be silently promoted to one. Absent is the
        // normal case — the usage dashboard then reports organization figures as unavailable and
        // everything else keeps working.
        'OPENAI_ADMIN_API_KEY' => ['type' => 'string', 'default' => '', 'secret' => true],
        'OPENAI_BASE_URL' => ['type' => 'string', 'default' => 'https://api.openai.com/v1'],
        'OPENAI_CHAT_MODEL' => ['type' => 'string', 'default' => ''],
        'OPENAI_VISION_MODEL' => ['type' => 'string', 'default' => ''],

        // OpenAI chat profile: the one synchronous call made from the web tier.
        'OPENAI_CHAT_CONNECT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 120],
        'OPENAI_CHAT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 45, 'min' => 1, 'max' => 300],
        'OPENAI_CHAT_MAX_RETRIES' => ['type' => 'int', 'default' => 1, 'min' => 0, 'max' => 5],
        'OPENAI_CHAT_RETRY_MAX_BACKOFF_SECONDS' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 60],

        // OpenAI worker profile: background ingestion driven by cron.
        'OPENAI_WORKER_CONNECT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 120],
        'OPENAI_WORKER_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 120, 'min' => 1, 'max' => 900],
        'OPENAI_WORKER_MAX_RETRIES' => ['type' => 'int', 'default' => 3, 'min' => 0, 'max' => 10],
        'OPENAI_WORKER_RETRY_MAX_BACKOFF_SECONDS' => ['type' => 'int', 'default' => 60, 'min' => 0, 'max' => 600],

        // OpenAI retrieval.
        'OPENAI_FILE_SEARCH_MAX_RESULTS' => ['type' => 'int', 'default' => 8, 'min' => 1, 'max' => 50],
        'OPENAI_INDEX_POLL_INTERVAL_SECONDS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 60],
        'OPENAI_INDEX_POLL_MAX_SECONDS' => ['type' => 'int', 'default' => 60, 'min' => 1, 'max' => 600],

        // Order58 Integration API. One shared Bearer token, one configurable base URL — change the token
        // here and every call updates. The base URL and token have no default (the client refuses to run
        // until both are set), so an unconfigured install simply skips sync rather than calling nowhere.
        'ORDER58_API_BASE_URL' => ['type' => 'string', 'default' => ''],
        'ORDER58_API_TOKEN' => ['type' => 'string', 'default' => '', 'secret' => true],
        'ORDER58_API_CONNECT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 120],
        'ORDER58_API_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 300],
        'ORDER58_API_MAX_RETRIES' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 10],
        'ORDER58_API_RETRY_MAX_BACKOFF_SECONDS' => ['type' => 'int', 'default' => 30, 'min' => 0, 'max' => 600],
        'ORDER58_API_PAGE_SIZE' => ['type' => 'int', 'default' => 100, 'min' => 1, 'max' => 500],
        'ORDER58_SYNC_MAX_ATTEMPTS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 20],
        'ORDER58_SYNC_PAGES_PER_RUN' => ['type' => 'int', 'default' => 1000, 'min' => 1, 'max' => 100000],
        // Recording import. OFF by default: the external recording API is gated by an IP allowlist, so
        // enabling it is a deliberate act on a server the client has allowlisted, never a side effect of
        // deploying. Attempts match the sync budget so two background features retry alike.
        'ORDER58_RECORDING_IMPORT_ENABLED' => ['type' => 'bool', 'default' => false],
        'ORDER58_RECORDING_IMPORT_MAX_ATTEMPTS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 20],
        // Case Order recordings are streamed from the provider when somebody presses Play or Download,
        // never stored. This caps how many such fetches run at once across every PHP worker, so a burst
        // of listeners cannot take every worker the rest of the application needs.
        'ORDER58_RECORDING_STREAM_MAX_CONCURRENT' => ['type' => 'int', 'default' => 4, 'min' => 1, 'max' => 64],
        // `fixture` answers every recording from local test files instead of the provider — so playback
        // can be exercised on a machine outside the client's IP allowlist without a single request
        // leaving it. Honoured ONLY when APP_ENV is dev or test; production always streams live.
        'ORDER58_RECORDING_STREAM_SOURCE' => [
            'type' => 'enum',
            'default' => 'live',
            'values' => ['live', 'fixture'],
        ],
        /*
         * The recording-duration rule for Manage Orders and Practice Orders: a Case Order whose every
         * call recording is longer than `total_amount × MULTIPLIER ÷ DIVISOR` minutes is hidden. See
         * App\Shared\Order58\RecordingDurationLimit, the one place the formula lives.
         *
         * Off by default, so a missing setting keeps the original listings. MULTIPLIER and DIVISOR are
         * bounded away from zero here, so a mistyped formula stops the application at startup rather
         * than dividing by zero or hiding every order.
         */
        'RECORDING_DURATION_FILTER_ENABLED' => ['type' => 'bool', 'default' => false],
        'RECORDING_DURATION_MULTIPLIER' => ['type' => 'float', 'default' => 2.0, 'min' => 0.0001, 'max' => 1000.0],
        'RECORDING_DURATION_DIVISOR' => ['type' => 'float', 'default' => 10.0, 'min' => 0.0001, 'max' => 1000.0],
        /*
         * Measuring each Case Order recording's duration once, in the background
         * (`kf:order58:call-recordings:measure-durations`). One HEAD request per recording, one at a
         * time, through the same slot gate as playback (ORDER58_RECORDING_STREAM_MAX_CONCURRENT).
         *   BATCH         recordings measured per run at most
         *   PAUSE_MS      wait between two requests, so a run never bursts at the provider
         *   RUN_SECONDS   a run stops starting new requests after this long
         *   MAX_ATTEMPTS  failed measurements are retried this many times in all, then left unmeasured
         *   RETRY_MINUTES first retry delay; each further retry doubles it, up to a day
         */
        'ORDER58_RECORDING_DURATION_BATCH' => ['type' => 'int', 'default' => 50, 'min' => 1, 'max' => 1000],
        'ORDER58_RECORDING_DURATION_PAUSE_MS' => ['type' => 'int', 'default' => 250, 'min' => 0, 'max' => 60000],
        'ORDER58_RECORDING_DURATION_RUN_SECONDS' => ['type' => 'int', 'default' => 50, 'min' => 5, 'max' => 3600],
        'ORDER58_RECORDING_DURATION_MAX_ATTEMPTS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 50],
        'ORDER58_RECORDING_DURATION_RETRY_MINUTES' => ['type' => 'int', 'default' => 15, 'min' => 1, 'max' => 1440],
        // Machine headroom the importer wants before it claims a recording. Sized from the work, not from
        // the box: a tick was measured at 44 MB steady and about 92 MB while ffprobe runs, so 350 MB is
        // roughly 3.8x the peak. Deliberately far below the transcription worker's threshold — that one
        // guards a 904 MB whisper job, and applying its number here would stall downloads on a small
        // server in exactly the conditions where the queue most needs feeding.
        'ORDER58_IMPORT_MIN_AVAILABLE_MB' => ['type' => 'int', 'default' => 350, 'min' => 0, 'max' => 1048576],
        // Per logical CPU, so one value holds on any host. Matches the transcription worker's figure:
        // "how busy is too busy" is a property of the machine, not of the work.
        'ORDER58_IMPORT_MAX_LOAD_PER_CORE' => ['type' => 'float', 'default' => 1.5, 'min' => 0.0, 'max' => 1000.0],
        // When false, Order58 store-profile documents stay in the DB/index but are hidden on the KB
        // documents list. Set true to show them again without code changes.
        'ORDER58_SHOW_STORE_PROFILE_DOCUMENTS' => ['type' => 'bool', 'default' => false],

        // WHICH ROWS THE STORE ORDER LISTINGS DRAW. Display only — see OrderListingMode.
        //
        // true  (default): one row per imported case order. A recording is shown where there is one,
        //                  and a recording whose order is not in the mirror is not listed.
        // false:           one row per recording group, which is what these pages listed before case
        //                  orders existed. An order with no recording is not listed.
        //
        // It is NOT a feature switch. Case orders and recordings are imported and stored the same way
        // either way; this decides what a listing is a list of. Flipping it changes a screen and loses
        // nothing, which is why it is one boolean and not a migration.
        //
        // It does not reach the Agent practice surface, which requires an order AND its audio always.
        'ORDER58_CASE_ORDER_PRIMARY' => ['type' => 'bool', 'default' => true],

        // Order58 fallback credential validation — a DIFFERENT host and API from the Integration API above,
        // reached only when that API explicitly rejects an agent's username/password. One URL and one static
        // Bearer token, declared once here, so changing the token is a single edit. Both default to empty:
        // an unconfigured install simply never uses the fallback.
        // The Orders API: a DIFFERENT host, verb and credential from the accounts/sync API above. Kept as
        // its own settings for the same reason ORDER58_VALIDATE_* are — one endpoint, one credential.
        // Single-speaker utterance segmentation. A caller or callee recording has one speaker and no
        // exchange to discover, but it does have pauses — these decide where one message ends.
        // Conservative defaults: the smallest gap measured between consecutive turns of one speaker in
        // a real sample was 510 ms, so 900 sits clear of it without reaching the 2.9-3.9 s median.
        'AUDIO_UTTERANCE_GAP_MS' => ['type' => 'int', 'default' => 900, 'min' => 200, 'max' => 5000],
        // A safety net for a monologue with no qualifying pause anywhere in it.
        'AUDIO_UTTERANCE_MAX_MS' => ['type' => 'int', 'default' => 20000, 'min' => 2000, 'max' => 120000],
        // Above this, a pause inside a sentence may end an utterance too — the fallback that keeps a
        // speaker who never punctuates from being cut mid-word by the cap above instead.
        'AUDIO_UTTERANCE_SOFT_MAX_MS' => ['type' => 'int', 'default' => 9000, 'min' => 1000, 'max' => 120000],
        // Below this a fragment is kept with the sentence it belongs to rather than standing alone.
        'AUDIO_UTTERANCE_MIN_MS' => ['type' => 'int', 'default' => 1200, 'min' => 0, 'max' => 10000],

        'ORDER58_ORDERS_API_URL' => ['type' => 'string', 'default' => ''],
        'ORDER58_ORDERS_API_TOKEN' => ['type' => 'string', 'default' => '', 'secret' => true],
        'ORDER58_ORDERS_CONNECT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 30],
        // Capped below the web server's own 60s so a slow provider cannot be the thing that 504s us.
        'ORDER58_ORDERS_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 25, 'min' => 1, 'max' => 40],
        // Measured, not guessed: one order is ~5.3 KB encoded and decodes to at most ~4x that, so 8 MB is
        // ~1,500 orders and ~20 MB of PHP arrays against a 128M limit.
        'ORDER58_ORDERS_MAX_RESPONSE_MB' => ['type' => 'int', 'default' => 8, 'min' => 1, 'max' => 24],
        // Total wall clock one sync may spend, checked between chunks. Under the 60s the web server
        // allows, so the request ends by itself rather than being cut off mid-write.
        'ORDER58_ORDERS_DEADLINE_SECONDS' => ['type' => 'int', 'default' => 45, 'min' => 5, 'max' => 55],

        /*
         * AI Order Training — Original Order synchronisation. It calls the two endpoints above
         * (`ORDER58_ORDERS_API_URL` and its item sibling) with the same `ORDER58_ORDERS_API_TOKEN`, and
         * reuses `ORDER58_ITEM_MAX_ATTEMPTS` for how often one order's items are retried.
         *
         * The item endpoint's URL. Empty means "the same host as ORDER58_ORDERS_API_URL, at
         * /api/order-item-data/list", which is where the provider serves it; set it only to override.
         */
        'ORDER58_ITEM_API_URL' => ['type' => 'string', 'default' => ''],
        // The widest range one Original Order request may name, in INCLUSIVE calendar dates. Re-measured
        // against the live API on 2026-12-08: 6 dates answer, 7 are now refused with HTTP 400 for every
        // store (on 2026-12-04, 7 still answered).
        'AI_TRAINING_SYNC_MAX_DATES' => ['type' => 'int', 'default' => 6, 'min' => 1, 'max' => 31],
        // How many order-item requests one sync sends to Order58 at the same time. The provider's 429
        // answer (with its Retry-After) still pauses the sync, whatever this says.
        'AI_TRAINING_SYNC_CONCURRENCY' => ['type' => 'int', 'default' => 8, 'min' => 1, 'max' => 16],
        // AI Order Training voice calls (OpenAI Realtime, the same provider and settings as Joymeal's
        // training). The key is the existing OPENAI_API_KEY; it never leaves the server.
        'AI_TRAINING_REALTIME_MODEL' => ['type' => 'string', 'default' => 'gpt-realtime-2.1'],
        'AI_TRAINING_REALTIME_VOICE' => ['type' => 'string', 'default' => 'marin'],
        // How the AI customer decides the employee has finished speaking: semantic_high (default, waits for a
        // finished thought), semantic_medium (the earlier setting) or server_vad (a fixed 500 ms of silence:
        // faster, but may answer into a mid-sentence pause).
        'AI_TRAINING_TURN_DETECTION' => ['type' => 'enum', 'default' => 'semantic_high', 'values' => ['semantic_high', 'semantic_medium', 'server_vad']],
        // Call safeguards, in seconds: the longest call, how long a silence lasts before the customer asks
        // "are you still there?", and how much longer before the call is hung up.
        'AI_TRAINING_MAX_CALL_SECONDS' => ['type' => 'int', 'default' => 600, 'min' => 60, 'max' => 3600],
        'AI_TRAINING_SILENCE_ASK_SECONDS' => ['type' => 'int', 'default' => 25, 'min' => 5, 'max' => 300],
        'AI_TRAINING_SILENCE_END_SECONDS' => ['type' => 'int', 'default' => 20, 'min' => 5, 'max' => 300],
        // When the employee has just asked the customer to hold on ("one moment", "let me check", "I'm typing it
        // in"), the silence before "are you still there?" grows to this; the hang-up still follows
        // AI_TRAINING_SILENCE_END_SECONDS later. Both voice providers (the floating panel and the session page).
        'AI_TRAINING_SILENCE_WAIT_SECONDS' => ['type' => 'int', 'default' => 60, 'min' => 10, 'max' => 600],
        // A live call proves it is alive with a heartbeat from the trainee's browser (every quarter of this, at
        // most 20 s). A call silent for longer than this — a crashed or closed browser, a lost connection —
        // is treated as disconnected: the attempt stays open and resumable, the trainee gets Call Again.
        'AI_TRAINING_CALL_STALE_SECONDS' => ['type' => 'int', 'default' => 120, 'min' => 10, 'max' => 3600],
        // The voice provider's API base. Only ever changed for automated tests, which point it at a local stand-in
        // so that no request reaches OpenAI.
        'AI_TRAINING_REALTIME_BASE_URL' => ['type' => 'string', 'default' => 'https://api.openai.com/v1'],
        // Google Gemini Live, the second voice provider a trainer may choose for NEW trainings (OpenAI stays the
        // default). Empty key = Gemini is offered as "not configured" and nothing is ever sent to Google. The key
        // stays on this server: the browser gets a short-lived, single-use token whose session setup (model,
        // voice, the customer's instructions and order) is locked by this server.
        'GEMINI_API_KEY' => ['type' => 'string', 'default' => '', 'secret' => true],
        'AI_TRAINING_GEMINI_MODEL' => ['type' => 'string', 'default' => 'gemini-4-live'],
        'AI_TRAINING_GEMINI_VOICE' => ['type' => 'string', 'default' => 'Kore'],
        'AI_TRAINING_GEMINI_LANGUAGE' => ['type' => 'string', 'default' => 'en-US'],
        // MINIMAL = the model's fast default mode (no thinking configuration is sent); LOW/MEDIUM/HIGH think more,
        // answer later, and only allow non-blocking tools without response scheduling.
        'AI_TRAINING_GEMINI_THINKING_LEVEL' => ['type' => 'enum', 'default' => 'MINIMAL', 'values' => ['MINIMAL', 'LOW', 'MEDIUM', 'HIGH']],
        // Gemini's own voice activity detection (OpenAI's is AI_TRAINING_TURN_DETECTION). Empty / 0 = Gemini's
        // default and nothing is sent. START LOW = fewer false starts from background noise (keyboard, kitchen);
        // END LOW = waits longer before deciding the employee has finished; SILENCE_MS = the silence that ends a
        // turn. Each trades speed for patience: try them on a live call before relying on them.
        'AI_TRAINING_GEMINI_START_SENSITIVITY' => ['type' => 'enum', 'default' => '', 'values' => ['LOW', 'HIGH']],
        'AI_TRAINING_GEMINI_END_SENSITIVITY' => ['type' => 'enum', 'default' => '', 'values' => ['LOW', 'HIGH']],
        'AI_TRAINING_GEMINI_SILENCE_MS' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => 5000],
        // The customer gives a delivery address in parts and, after each part, leaves the employee this long to type
        // before giving the next one by itself (Gemini's `wait_for_typing` tool; OpenAI has none). Any word from the employee
        // ends the wait at once. 0 = no extra typing time: the customer goes on with the next part straight away.
        'AI_TRAINING_TYPING_PAUSE_MS' => ['type' => 'int', 'default' => 3000, 'min' => 0, 'max' => 10000],
        // Training call recordings (owner request 2026-12-10, "one call recording for every five training attempts"):
        // each agent's or trainee's every Nth training attempt — counted per person, from the first call that connects
        // while this is on — is recorded (their microphone and the AI customer, both sides) for administrators to
        // review. Off: no new attempt is counted or recorded; what was recorded stays. Changing the interval never
        // re-decides an attempt already counted. Files live in a private directory, never under public/.
        'AI_TRAINING_RECORDING_ENABLED' => ['type' => 'bool', 'default' => false],
        'AI_TRAINING_RECORDING_INTERVAL' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 1000],
        'AI_TRAINING_RECORDING_DIR' => ['type' => 'string', 'default' => '@runtime/ai-training-recordings'],
        'AI_TRAINING_RECORDING_MAX_MB' => ['type' => 'int', 'default' => 50, 'min' => 1, 'max' => 500],
        // 0 = keep every recording (no automatic deletion). N = `kf:ai-training:recordings:prune` deletes recordings
        // older than N days when it is run (nothing runs it on its own).
        'AI_TRAINING_RECORDING_RETENTION_DAYS' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => 3650],
        // AI Training Reports: the performance bands (lower bounds of Excellent, Good and Needs Improvement, in
        // percent, descending; below the last = Requires Training) and the completed, scored attempts a person needs
        // before any band is shown or they are ranked (fewer = "Insufficient data"). Approved by the owner on
        // 2026-12-10 (95/85/70, at least 5). Presentation only — no score, pass/fail or approval depends on them.
        'AI_TRAINING_REPORT_BANDS' => ['type' => 'string', 'default' => '95,85,70'],
        'AI_TRAINING_REPORT_MIN_COMPLETED' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100],
        // The Gemini API base for this server's REST requests (the short-lived token), and the Live WebSocket
        // the trainee's browser opens. The WebSocket may be given as an origin (the documented ephemeral-token
        // path is added) or as a full URL; empty = derived from the API base. The content-security policy of
        // the AI Order Training pages follows the WebSocket's origin, so changing either needs no web server
        // change. Automated tests point both at a local stand-in so that no request reaches Google.
        'GEMINI_API_BASE_URL' => ['type' => 'string', 'default' => 'https://generativelanguage.googleapis.com'],
        'GEMINI_WEBSOCKET_URL' => ['type' => 'string', 'default' => ''],

        // The receipt endpoint of that same order-data API, with its own credential so it can be
        // rotated on its own. Both default to empty, and an empty token means the View Receipt column
        // renders as unavailable and says why — it never falls back to the Orders token above.
        'ORDER58_RECEIPT_API_URL' => ['type' => 'string', 'default' => ''],
        'ORDER58_RECEIPT_API_TOKEN' => ['type' => 'string', 'default' => '', 'secret' => true],
        'ORDER58_RECEIPT_CONNECT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 30],
        // Shorter than the orders call: this one runs while somebody watches a blank tab, and a
        // receipt is one small image rather than a page of orders.
        'ORDER58_RECEIPT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 40],
        // A printed receipt is an image of one page. Anything past this is not a receipt, and the read
        // is abandoned rather than buffered.
        'ORDER58_RECEIPT_MAX_RESPONSE_MB' => ['type' => 'int', 'default' => 8, 'min' => 1, 'max' => 24],

        'ORDER58_VALIDATE_API_URL' => ['type' => 'string', 'default' => ''],
        'ORDER58_VALIDATE_API_TOKEN' => ['type' => 'string', 'default' => '', 'secret' => true],
        // Short on purpose: this call happens AFTER a failed primary call, so its latency is additive on the
        // slowest login path.
        'ORDER58_VALIDATE_CONNECT_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 60],
        'ORDER58_VALIDATE_TIMEOUT_SECONDS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 60],
        // How stale an `order58_agents` row may be and still be trusted to authorize a fallback login.
        // 72h tolerates two missed daily agent syncs (scheduled 01:00 America/New_York).
        'ORDER58_VALIDATE_MAX_MIRROR_AGE_HOURS' => ['type' => 'int', 'default' => 72, 'min' => 1, 'max' => 720],

        // Order58 ORIGINAL ORDER ITEMS — what is left after Stage 7a.
        //
        // The per-order items ENDPOINT is gone: the Case Order response carries each order's lines
        // inside the order, so there is nothing to fetch one order at a time and no credential,
        // timeout, lease or kill switch to configure for it.
        //
        // This one survives because the ORDERS sync reads `items_attempts` when deciding whether an
        // order is still due. Nothing writes that column any more, so it only ever sees values left
        // behind by past runs.
        'ORDER58_ITEM_MAX_ATTEMPTS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 20],

        // Order58 CASE ORDER MIXED. The endpoint that replaces the orders + items pair: one request
        // returns recent orders WITH their lines, so there is no per-order backlog to drain.
        //
        // **The client permits ONE request a day.** That is rationed by a unique index on the business
        // day, not by anything here — see order58_case_order_sync_runs.
        'ORDER58_CASE_ORDER_API_URL' => ['type' => 'string', 'default' => ''],
        'ORDER58_CASE_ORDER_API_TOKEN' => ['type' => 'string', 'default' => '', 'secret' => true],
        // How the credential travels. `query` is the provider's own PHP example (?access-token=);
        // `bearer` is an Authorization header, which a Postman capture also answered 200 to. Settable
        // so a change of provider mind is configuration rather than an edit.
        'ORDER58_CASE_ORDER_API_AUTH' => [
            'type' => 'enum',
            'default' => 'query',
            'values' => ['query', 'bearer'],
        ],
        // The calendar the one-a-day allowance is counted against. The client's day is not UTC's, and
        // a run at 23:30 local must not become eligible again forty minutes later.
        'ORDER58_CASE_ORDER_TIMEZONE' => ['type' => 'string', 'default' => 'America/New_York'],

        // Whether Load Calls may start a synchronisation. A manual press is unaffected.
        'ORDER58_CASE_ORDER_AUTO_SYNC_ENABLED' => ['type' => 'bool', 'default' => true],
        // Below this age a completed run is reused instead of starting another. Ours to waive.
        'ORDER58_CASE_ORDER_MIN_REFRESH_SECONDS' => ['type' => 'int', 'default' => 600, 'min' => 0, 'max' => 86400],
        // THE PROVIDER'S OWN FLOOR between requests, and a different question from the one above.
        // Defaults to a day because that is the only limit the client has actually stated; widen it
        // only once they confirm. A manual synchronisation does NOT bypass this.
        // Automatic callers only; a manual synchronisation is never gated by it.
        'ORDER58_CASE_ORDER_MIN_PROVIDER_GAP_SECONDS' => ['type' => 'int', 'default' => 86400, 'min' => 0, 'max' => 604800],
        // How long a claim is believed before recovery may close it. Concurrency, not rationing.
        'ORDER58_CASE_ORDER_LEASE_SECONDS' => ['type' => 'int', 'default' => 900, 'min' => 60, 'max' => 7200],

        /*
         * Which data source the Manage Orders picker opens on: `case_orders`, `uploaded_audio` or `all`.
         *
         * The ONE place this default lives. An explicit `?audio=` in the URL always wins, so this
         * decides nothing but the landing state of a page opened with no parameters.
         *
         * `string` rather than `enum` on purpose: an unrecognised enum value throws at startup, and a
         * typo in which chip a page opens on must not be able to stop the application. The value is
         * normalised — with a safe fallback to `case_orders` — in
         * {@see \App\Order58\Domain\StoreAudioFilter::fromConfiguredDefault()}.
         */
        'MANAGE_ORDERS_DEFAULT_SOURCE' => ['type' => 'string', 'default' => 'case_orders'],

        // How long before the Orders page shows a per-operation batch as stalled. A display state,
        // never a verdict. Local only — nothing is fetched to decide it.
        'ORDER58_ITEM_BATCH_STALLED_SECONDS' => ['type' => 'int', 'default' => 180, 'min' => 30, 'max' => 3600],

        // Order Testing: where the Order58 listener drops demo/test order documents.
        //
        // LOCAL-FIRST on purpose. The production listener writes to `/data/orders/demo_mix_orders`, but
        // that path is not the default here: a development machine has no such directory, and a default
        // pointing at an absolute production path is one typo away from `/data/orders/mix_orders`, which
        // holds LIVE customer orders. The importer refuses any directory that is, or is inside, a
        // segment named `mix_orders` — see DemoOrderDirectory — but configuration should not rely on
        // that alone. Production sets this explicitly in its own `.env`.
        'ORDER_TESTING_DEMO_ORDERS_DIR' => ['type' => 'string', 'default' => '@runtime/order-testing/demo_mix_orders'],
        // When the unified order scoring (version 2: Customer 15, Order 20, Delivery address 15, Items 50)
        // went live, as a UTC date-time ("2026-12-08 12:00:00"). Orders submitted from then on are scored
        // with it in Manage Orders, Practice Orders and AI Order Training; orders submitted before keep the
        // earlier method, so no result ever shown changes. Empty = not live yet (everything stays version 1).
        'ORDER_SCORING_V2_SINCE' => ['type' => 'string', 'default' => ''],
        // How long one Demo URL click holds its source order. Only one attempt may be open per store
        // and source order at a time — Order58 returns no correlation token, so the open attempt is the
        // only thing that can attribute an arriving demo order to a person. Without an expiry, one
        // operator who clicked and walked away would hold that order shut for everyone, permanently.
        'ORDER_TESTING_ATTEMPT_TTL_MINUTES' => ['type' => 'int', 'default' => 60, 'min' => 5, 'max' => 1440],

        /*
         * Topic Management: the Order58 stores a topic may not be newly saved against — the test and
         * demo accounts — as a comma-separated list of store ids.
         *
         * A list rather than a rule because nothing in Order58's data marks a store as a test or demo
         * account, and a name match would one day hide a real store. Empty excludes nothing. Read as
         * a string and parsed leniently in {@see \App\Practice\Domain\ExcludedStoreIds}, so a typo
         * drops one id rather than stopping the application.
         */
        'PRACTICE_TOPIC_EXCLUDED_STORE_IDS' => ['type' => 'string', 'default' => ''],

        // Storage and upload limits.
        'KNOWLEDGE_STORAGE_PATH' => ['type' => 'string', 'default' => '@runtime/storage'],
        'MAX_UPLOAD_SIZE_MB' => ['type' => 'int', 'default' => 25, 'min' => 1, 'max' => 512],
        'MAX_IMAGE_UPLOAD_SIZE_MB' => ['type' => 'int', 'default' => 8, 'min' => 1, 'max' => 512],
        'MAX_DOCUMENTS_PER_KNOWLEDGE_BASE' => ['type' => 'int', 'default' => 200, 'min' => 1, 'max' => 100000],
        'IMAGE_MAX_WIDTH' => ['type' => 'int', 'default' => 12000, 'min' => 1, 'max' => 100000],
        'IMAGE_MAX_HEIGHT' => ['type' => 'int', 'default' => 12000, 'min' => 1, 'max' => 100000],

        // Background worker.
        'DOCUMENT_WORKER_BATCH_SIZE' => ['type' => 'int', 'default' => 1, 'min' => 1, 'max' => 100],
        'DOCUMENT_MAX_PROCESSING_ATTEMPTS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 20],
        'DOCUMENT_PROCESSING_TIMEOUT_MINUTES' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 1440],
        'DOCUMENT_RETRY_BASE_SECONDS' => ['type' => 'int', 'default' => 60, 'min' => 1, 'max' => 86400],
        'DOCUMENT_WORKER_LOCK_PATH' => ['type' => 'string', 'default' => '@runtime/locks/worker.lock'],
        'AI_OPERATION_MAX_ATTEMPTS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 20],
        'AI_OPERATION_RECONCILE_WINDOW_MINUTES' => ['type' => 'int', 'default' => 120, 'min' => 1, 'max' => 10080],

        // PDF ingestion policy.
        'PDF_MIN_TEXT_CHARS_PER_PAGE' => ['type' => 'int', 'default' => 100, 'min' => 1, 'max' => 100000],
        'PDF_TEXT_PROBE_MAX_BYTES' => ['type' => 'int', 'default' => 26214400, 'min' => 1024],
        'PDF_VISION_MAX_PAGES' => ['type' => 'int', 'default' => 50, 'min' => 1, 'max' => 1000],
        'PDF_VISION_MAX_BYTES' => ['type' => 'int', 'default' => 26214400, 'min' => 1024],

        // Chat.
        'CHAT_HISTORY_MESSAGE_LIMIT' => ['type' => 'int', 'default' => 10, 'min' => 0, 'max' => 200],
        'CHAT_HISTORY_CHAR_LIMIT' => ['type' => 'int', 'default' => 8000, 'min' => 0, 'max' => 500000],
        'CHAT_MAX_QUESTION_LENGTH' => ['type' => 'int', 'default' => 2000, 'min' => 1, 'max' => 100000],
        'CHAT_MAX_OUTPUT_TOKENS' => ['type' => 'int', 'default' => 1200, 'min' => 1, 'max' => 100000],
        'CHAT_REQUIRE_CITATIONS' => ['type' => 'bool', 'default' => true],
        'CHAT_FORCE_FILE_SEARCH' => ['type' => 'bool', 'default' => true],
        'CHAT_MIN_CITATION_SCORE' => ['type' => 'float', 'default' => 0.0, 'min' => 0.0, 'max' => 1.0],
        'CHAT_FALLBACK_MESSAGE' => [
            'type' => 'string',
            'default' => 'I could not find enough information in the selected knowledge base to answer that question.',
        ],
        // A reasoning model bills its thinking against CHAT_MAX_OUTPUT_TOKENS. Left unbounded, a broad
        // question can spend the entire budget reasoning and return no citable answer at all.
        'CHAT_REASONING_EFFORT' => [
            'type' => 'enum',
            'default' => 'low',
            'values' => ['minimal', 'low', 'medium', 'high'],
        ],
        // Retrieval width for questions that ask for every match rather than the best one.
        'CHAT_EXHAUSTIVE_MAX_RESULTS' => ['type' => 'int', 'default' => 20, 'min' => 1, 'max' => 50],
        'CHAT_TRUNCATED_MESSAGE' => [
            'type' => 'string',
            'default' => 'The answer was cut short before it could be completed. '
                . 'Please ask for a narrower part of it — for example one section or one record at a time.',
        ],

        // Audio to Text — local toolchain. Every transcription runs on this machine; no audio is ever
        // sent to an external service. Paths are verified at worker start, not here, so a machine without
        // whisper.cpp still boots the application and reports a friendly error on the page instead.
        'FFMPEG_BINARY' => ['type' => 'string', 'default' => '/usr/bin/ffmpeg'],
        'FFPROBE_BINARY' => ['type' => 'string', 'default' => '/usr/bin/ffprobe'],
        'WHISPER_BINARY' => ['type' => 'string', 'default' => '/opt/whisper.cpp/build/bin/whisper-cli'],
        // Multilingual, deliberately not `ggml-small.en.bin`: recordings mix English, Spanish, Gujarati
        // and Hindi, and the `.en` model would transcribe all of it as though it were English.
        'WHISPER_MODEL' => ['type' => 'string', 'default' => '/opt/whisper.cpp/models/ggml-small.bin'],
        // Empty resolves to `@runtime/audio-to-text`, which is outside the web root and already writable
        // by the web-server user. Never `public/`: a queued recording must not be reachable over HTTP.
        'AUDIO_TRANSCRIPTION_TEMP_DIR' => ['type' => 'string', 'default' => ''],
        'AUDIO_TRANSCRIPTION_MAX_SIZE' => ['type' => 'int', 'default' => 31457280, 'min' => 1024, 'max' => 1073741824],
        'AUDIO_TRANSCRIPTION_MAX_DURATION' => ['type' => 'int', 'default' => 300, 'min' => 1, 'max' => 7200],
        'AUDIO_TRANSCRIPTION_TIMEOUT' => ['type' => 'int', 'default' => 600, 'min' => 1, 'max' => 7200],
        // One thread, measured: whisper `-t 1` uses 99% of exactly one core and 834 MB on this machine.
        // Raising it lets one demo transcription saturate the box; see docs/AUDIO_TO_TEXT.md.
        'AUDIO_TRANSCRIPTION_THREADS' => ['type' => 'int', 'default' => 1, 'min' => 1, 'max' => 64],
        // Cap on QUEUED + PROCESSING jobs across the whole installation, NOT per administrator.
        // 0 = unlimited, which is the default: an administrator should be able to hand the machine
        // more work without waiting. Concurrency is the worker's job, not the upload form's.
        'AUDIO_TRANSCRIPTION_MAX_QUEUE' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => 100000],
        // 0 = keep completed conversations indefinitely, which is this project's default: the
        // transcripts are intended to be read back later, so nothing expires them on a timer. A
        // positive value turns on automatic expiry after that many seconds (2592000 = 30 days).
        'AUDIO_TRANSCRIPTION_RETENTION_SECONDS' => ['type' => 'int', 'default' => 0, 'min' => 0, 'max' => 315360000],
        'AUDIO_TRANSCRIPTION_STALE_AFTER' => ['type' => 'int', 'default' => 1200, 'min' => 60, 'max' => 86400],
        'AUDIO_TRANSCRIPTION_WORKER_SLEEP' => ['type' => 'int', 'default' => 2, 'min' => 1, 'max' => 300],

        // Audio to Text — worker liveness and admission control.
        'AUDIO_WORKER_HEARTBEAT_SECONDS' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 300],
        'AUDIO_WORKER_STALE_AFTER' => ['type' => 'int', 'default' => 30, 'min' => 5, 'max' => 3600],
        // Three missed minute-ticks. Distinguishes "scheduled, between ticks" from "the schedule stopped".
        'AUDIO_WORKER_TICK_STALE_AFTER' => ['type' => 'int', 'default' => 180, 'min' => 10, 'max' => 86400],
        // Provisional: 1.8x the measured 834 MB whisper peak. Re-derive once diarization RSS is measured.
        'AUDIO_WORKER_MIN_AVAILABLE_MB' => ['type' => 'int', 'default' => 1500, 'min' => 0, 'max' => 1048576],
        'AUDIO_WORKER_MAX_LOAD_PER_CORE' => ['type' => 'float', 'default' => 1.5, 'min' => 0.0, 'max' => 1000.0],
        // Comma-separated lock files belonging to OTHER projects that also run whisper on this machine.
        // Taken with a non-blocking flock before a job is claimed, so two projects cannot start whisper
        // in the same instant. A configured lock that is held, missing or unreadable defers the tick —
        // blank this setting to opt out entirely. See docs/AUDIO_TO_TEXT.md.
        'AUDIO_WORKER_FOREIGN_LOCKS' => ['type' => 'string', 'default' => ''],
        // Best-effort only, and deliberately labelled so: a process scan cannot be race-free. It catches a
        // foreign worker started by hand, which takes no cron lock. It is not an exclusivity guarantee.
        'AUDIO_WORKER_YIELD_TO_OTHER_WHISPER' => ['type' => 'bool', 'default' => true],

        // Audio to Text — speaker separation. Off until the local diarization toolchain is installed;
        // transcription works fully either way and jobs report NOT_SUPPORTED rather than failing.
        'AUDIO_DIARIZATION_ENABLED' => ['type' => 'bool', 'default' => false],
        'AUDIO_DIARIZATION_BINARY' => ['type' => 'string', 'default' => '/opt/audio-diarization/venv/bin/python3'],
        'AUDIO_DIARIZATION_SEGMENTATION_MODEL' => ['type' => 'string', 'default' => '/opt/audio-diarization/models/segmentation.onnx'],
        'AUDIO_DIARIZATION_EMBEDDING_MODEL' => ['type' => 'string', 'default' => '/opt/audio-diarization/models/embedding.onnx'],
        'AUDIO_DIARIZATION_TIMEOUT' => ['type' => 'int', 'default' => 300, 'min' => 1, 'max' => 7200],
        'AUDIO_DIARIZATION_MIN_CONFIDENCE' => ['type' => 'float', 'default' => 0.55, 'min' => 0.0, 'max' => 1.0],
        'AUDIO_DIARIZATION_MAX_SPEAKERS' => ['type' => 'int', 'default' => 2, 'min' => 0, 'max' => 20],
        // How far a transcribed token may sit outside every detected speech region and still be
        // attributed to the nearest speaker.
        //
        // Diarization marks *speech*, not the pauses between it, so it typically covers only half to
        // two-thirds of a recording. Whisper's token timestamps run straight across those pauses. On the
        // reference call the diarizer left 44% of the audio uncovered across 21 gaps (median 1.2s), and
        // without this tolerance a third of all tokens were attributed to nobody. Measured attribution
        // by token duration: 74% at 0ms, 95% at 1000ms, 99% at 1500ms, flat thereafter.
        'AUDIO_DIARIZATION_BOUNDARY_TOLERANCE_MS' => ['type' => 'int', 'default' => 1500, 'min' => 0, 'max' => 10000],

        // Audio to Text — Deepgram, the optional cloud transcription provider. Speech-to-text ONLY:
        // speaker separation stays with the local diarizer above. Leaving the key blank simply means
        // Deepgram cannot be selected; Whisper is unaffected, and the worker starts either way.
        'DEEPGRAM_API_KEY' => ['type' => 'string', 'default' => '', 'secret' => true],
        'DEEPGRAM_BASE_URL' => ['type' => 'string', 'default' => 'https://api.deepgram.com/v1/listen'],
        // Keyterm Prompting below requires a Nova-3 model; an older model transcribes without hints.
        'DEEPGRAM_MODEL' => ['type' => 'string', 'default' => 'nova-3'],
        // A DEPLOYMENT decision, not a property of this project. `multi` handles code-switching within a
        // call; a single-language value such as `en` is cheaper and handles accent variation perfectly
        // well on its own. See docs/server/deepgram_flow.txt.
        'DEEPGRAM_LANGUAGE' => ['type' => 'string', 'default' => 'multi'],
        // Punctuation, capitalisation and number formatting. Worth having: the token stream a reviewer
        // edits then matches the transcript they were shown.
        'DEEPGRAM_SMART_FORMAT' => ['type' => 'bool', 'default' => true],
        // Spoken numbers as digits: "twenty five" -> "25". Deepgram's own default is false, and that is
        // kept here — `smart_format` above already formats numbers for English, so this is the narrower
        // switch to reach for only when a real recording shows it still needed.
        'DEEPGRAM_NUMERALS' => ['type' => 'bool', 'default' => false],
        'DEEPGRAM_TIMEOUT' => ['type' => 'int', 'default' => 120, 'min' => 1, 'max' => 7200],
        // Comma-separated recognition hints — terms the model would otherwise mishear ("wonton" as
        // "one ton"). Trimmed and de-duplicated before use. Deepgram accepts at most 100 of them within
        // a 500-token budget; the count is checked here, the budget is Deepgram's to enforce.
        'DEEPGRAM_KEYTERMS' => ['type' => 'string', 'default' => ''],

        // Audio to Text — Deepgram Aura, the text-to-SPEECH side. Entirely separate from the block
        // above: it re-speaks a transcript that already exists, and nothing here can affect how audio is
        // transcribed. The API key is deliberately NOT duplicated — `DEEPGRAM_API_KEY` is reused, so
        // there is one secret to rotate rather than two to forget.
        //
        // Leaving the models blank means AI audio simply cannot be generated. It is reported on the page
        // that offers it and by the TTS worker alone; the transcription worker never reads any of this,
        // because anything it validated at startup could stop the whole queue over a typo here.
        //
        // A full URL rather than a base, matching DEEPGRAM_BASE_URL above.
        'DEEPGRAM_TTS_URL' => ['type' => 'string', 'default' => 'https://api.deepgram.com/v1/speak'],
        // One stable voice per role, and they must differ or a mixed conversation is unreadable by ear.
        // Both defaults are from Deepgram's own customer-service list. `aura-2-*-en` voices are English:
        // a deployment transcribing another language should choose accordingly.
        'DEEPGRAM_TTS_MODEL_CUSTOMER' => ['type' => 'string', 'default' => 'aura-2-thalia-en'],
        'DEEPGRAM_TTS_MODEL_AGENT' => ['type' => 'string', 'default' => 'aura-2-arcas-en'],
        // One voice per *side*, for a recording that holds only one. Separate from the two above
        // because Caller and Callee say who dialled while Customer and Agent say who works for the
        // restaurant, and either party can place a call. The defaults borrow the voices already
        // configured so an existing deployment generates correctly without editing anything — a
        // convenience about which sound to use, not a claim that a Caller is a Customer. Unlike the
        // pair above these two may match: they are never heard in the same file.
        'DEEPGRAM_TTS_MODEL_CALLER' => ['type' => 'string', 'default' => 'aura-2-thalia-en'],
        'DEEPGRAM_TTS_MODEL_CALLEE' => ['type' => 'string', 'default' => 'aura-2-arcas-en'],
        'DEEPGRAM_TTS_SAMPLE_RATE' => ['type' => 'int', 'default' => 24000, 'min' => 8000, 'max' => 48000],
        // Characters per request. Deepgram documents a 2000-character ceiling for Aura and answers 413
        // above it, so the ceiling is the maximum rather than the default — the margin absorbs any
        // counting disagreement without a paid round trip to discover it.
        'DEEPGRAM_TTS_MAX_CHARS' => ['type' => 'int', 'default' => 1900, 'min' => 100, 'max' => 2000],
        'DEEPGRAM_TTS_TIMEOUT' => ['type' => 'int', 'default' => 120, 'min' => 1, 'max' => 3600],
        // Silence between TURNS, not between the chunks of one turn. Two people running into each other
        // without a breath is the difference between a recording that trains and one nobody finishes.
        // Zero disables it.
        //
        // Two seconds, which is long for a conversation and deliberate: this audio is listened to for
        // training, where the pause is when the listener decides what they would have said next. It
        // applies to every rendition with more than one turn, a single-side recording included.
        //
        // Milliseconds rather than seconds so a half-second adjustment is expressible — 1500 rather than
        // a fraction this reader would have to parse. Changing it changes {@see TtsRenderKey}, so every
        // existing rendition then reads as "generated with a different voice setting" and offers a
        // regeneration. Nothing regenerates on its own; the money is still spent by a person.
        'DEEPGRAM_TTS_GAP_MS' => ['type' => 'int', 'default' => 2000, 'min' => 0, 'max' => 5000],
        // `mp3` or `wav`. Linear16 at 24 kHz mono is 48 kB per second and the default retention keeps
        // audio forever; mp3 at 64 kbps is six times smaller for speech nobody is going to master from
        // (measured: 1.5 MB against ~9 MB on a 188-second rendition). `wav` stays available.
        'DEEPGRAM_TTS_OUTPUT_FORMAT' => ['type' => 'string', 'default' => 'mp3'],
        // How many times a rendition may be attempted before it needs an explicit click. Every attempt
        // is billed, so this is a spend limit rather than a reliability setting.
        'DEEPGRAM_TTS_MAX_ATTEMPTS' => ['type' => 'int', 'default' => 3, 'min' => 1, 'max' => 10],
    ];

    /** @var array<string, bool|float|int|string> */
    private static array $values = [];

    /**
     * Read, validate and cache every supported variable.
     *
     * Throws on malformed input (a non-numeric integer, an out-of-range value, an unknown `APP_ENV`).
     * It deliberately does *not* throw on a missing credential: required-ness is enforced by the
     * parameter object that consumes it, so a unit test or an unrelated console command is not forced
     * to carry a full production configuration.
     */
    public static function prepare(): void
    {
        self::$values = [];

        foreach (self::SPEC as $key => $spec) {
            self::$values[$key] = self::coerce($key, $spec, self::rawValue($key));
        }
    }

    /**
     * @return non-empty-string
     */
    public static function appEnv(): string
    {
        /** @var non-empty-string */
        return self::string('APP_ENV');
    }

    public static function isDev(): bool
    {
        return self::appEnv() === self::DEV;
    }

    public static function isTest(): bool
    {
        return self::appEnv() === self::TEST;
    }

    public static function isProd(): bool
    {
        return self::appEnv() === self::PROD;
    }

    /**
     * @return non-empty-string|null
     */
    public static function appHostPath(): ?string
    {
        $value = self::string('APP_HOST_PATH');

        return $value === '' ? null : $value;
    }

    /**
     * URL prefix the application is mounted on, normalised to `''` or `/segment[/segment...]`.
     *
     * An empty string means the application owns the domain root, which is the default and the shape
     * the routes are written in. When it is not empty the front end still passes the full path through,
     * so {@see \App\Shared\Web\Middleware\BasePathMiddleware} strips the prefix before routing and puts
     * it back on every generated URL. Normalising here — rather than at each call site — means
     * `/knowledge-forge`, `knowledge-forge/` and `/knowledge-forge/` all behave identically.
     */
    public static function appBasePath(): string
    {
        $value = trim(self::string('APP_BASE_PATH'), " \t\n\r\0\x0B/");

        return $value === '' ? '' : '/' . $value;
    }

    public static function appC3(): bool
    {
        return self::bool('APP_C3');
    }

    public static function appDebug(): bool
    {
        return self::bool('APP_DEBUG');
    }

    public static function string(string $key): string
    {
        $value = self::value($key, 'string');

        return (string) $value;
    }

    public static function int(string $key): int
    {
        $value = self::value($key, 'int');

        return (int) $value;
    }

    public static function float(string $key): float
    {
        $value = self::value($key, 'float');

        return (float) $value;
    }

    public static function bool(string $key): bool
    {
        return (bool) self::value($key, 'bool');
    }

    /**
     * Digest of the fully resolved configuration, safe to print and to compare across tiers.
     *
     * Secret values contribute a truncated SHA-256 of their content rather than the content itself, so
     * an operator can prove that PHP-FPM and the cron worker resolved *identical* configuration without
     * either process ever emitting a password or an API key.
     *
     * @return non-empty-string
     */
    public static function fingerprint(): string
    {
        /** @var non-empty-string */
        return hash('sha256', implode("\n", self::describe()));
    }

    /**
     * Human-readable, secret-free rendering of the resolved configuration, sorted by key.
     *
     * @return list<string>
     */
    public static function describe(): array
    {
        $lines = [];

        foreach (self::SPEC as $key => $spec) {
            $lines[] = $key . '=' . self::renderValue($key, $spec);
        }

        sort($lines);

        return $lines;
    }

    /**
     * Keys whose value is a credential. Used by reporting so it can label them without printing them.
     *
     * @return list<string>
     */
    public static function secretKeys(): array
    {
        $keys = [];

        foreach (self::SPEC as $key => $spec) {
            if ($spec['secret'] ?? false) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * @psalm-param SpecEntry $spec
     */
    private static function renderValue(string $key, array $spec): string
    {
        $value = self::$values[$key] ?? '';

        if ($spec['secret'] ?? false) {
            $raw = (string) $value;

            return $raw === '' ? '<unset>' : 'sha256:' . substr(hash('sha256', $raw), 0, 8);
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        $rendered = (string) $value;

        return $rendered === '' ? '<unset>' : $rendered;
    }

    private static function value(string $key, string $expected): bool|float|int|string
    {
        if (!array_key_exists($key, self::SPEC)) {
            throw new RuntimeException(sprintf('Unknown environment key "%s".', $key));
        }

        if (self::SPEC[$key]['type'] !== $expected && !($expected === 'string' && self::SPEC[$key]['type'] === 'enum')) {
            throw new RuntimeException(
                sprintf(
                    'Environment key "%s" is declared as "%s" but was read as "%s".',
                    $key,
                    self::SPEC[$key]['type'],
                    $expected,
                ),
            );
        }

        if (!array_key_exists($key, self::$values)) {
            self::prepare();
        }

        return self::$values[$key];
    }

    /**
     * @psalm-param SpecEntry $spec
     */
    private static function coerce(string $key, array $spec, ?string $raw): bool|float|int|string
    {
        if ($raw === null || $raw === '') {
            /** @var bool|float|int|string */
            return $spec['default'] ?? '';
        }

        switch ($spec['type']) {
            case 'bool':
                $value = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) {
                    throw self::invalid($key, $raw, 'a boolean ("true", "false", "1", "0", "yes", "no")');
                }
                return $value;

            case 'int':
                if (!is_numeric($raw) || (string) (int) $raw !== trim($raw)) {
                    throw self::invalid($key, $raw, 'an integer');
                }
                return self::assertRange($key, (int) $raw, $spec);

            case 'float':
                if (!is_numeric($raw)) {
                    throw self::invalid($key, $raw, 'a number');
                }
                return self::assertRange($key, (float) $raw, $spec);

            case 'enum':
                $allowed = $spec['values'] ?? [];
                if (!in_array($raw, $allowed, true)) {
                    throw self::invalid($key, $raw, sprintf('one of "%s"', implode('", "', $allowed)));
                }
                return $raw;

            default:
                return $raw;
        }
    }

    /**
     * @psalm-param SpecEntry $spec
     */
    private static function assertRange(string $key, float|int $value, array $spec): float|int
    {
        $min = $spec['min'] ?? null;
        $max = $spec['max'] ?? null;

        if ($min !== null && $value < $min) {
            throw self::invalid($key, (string) $value, sprintf('>= %s', $min));
        }

        if ($max !== null && $value > $max) {
            throw self::invalid($key, (string) $value, sprintf('<= %s', $max));
        }

        return $value;
    }

    /**
     * The offending value is echoed only for non-secret keys; for a credential we say that it is
     * malformed without reproducing it in a log, a stack trace or an error page.
     */
    private static function invalid(string $key, string $raw, string $expectation): RuntimeException
    {
        $isSecret = self::SPEC[$key]['secret'] ?? false;

        return new RuntimeException(
            $isSecret
                ? sprintf('Environment variable %s is invalid. Expected %s.', $key, $expectation)
                : sprintf('Environment variable %s="%s" is invalid. Expected %s.', $key, $raw, $expectation),
        );
    }

    private static function rawValue(string $key): ?string
    {
        $value = getenv($key, true);
        if ($value !== false) {
            return $value;
        }

        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        return isset($_ENV[$key]) ? (string) $_ENV[$key] : null;
    }
}
