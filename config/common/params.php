<?php

declare(strict_types=1);

use App\Agent\Application\CurrentAgent;
use App\Auth\Application\CurrentAdmin;
use App\Auth\Application\CurrentImpersonation;
use App\Environment;
use App\Shared\ApplicationParams;
use App\Shared\Web\Flash\FlashMessages;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Assets\AssetManager;
use Yiisoft\Definitions\Reference;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Yii\View\Renderer\CsrfViewInjection;

// Environment variables are read here and nowhere else. `config/common/di/app-params.php` turns these
// arrays into typed readonly objects, which is all that application services ever see.
return [
    'application' => require __DIR__ . '/application.php',

    // The one application timezone (business/scheduling/display). DB storage stays UTC.
    'app/timezone' => Environment::string('APP_TIMEZONE'),

    'app/auth' => [
        'maxLoginAttempts' => Environment::int('AUTH_MAX_LOGIN_ATTEMPTS'),
        'loginWindowMinutes' => Environment::int('AUTH_LOGIN_WINDOW_MINUTES'),
        'loginLockoutMinutes' => Environment::int('AUTH_LOGIN_LOCKOUT_MINUTES'),
        'impersonationMaxMinutes' => Environment::int('AUTH_IMPERSONATION_MAX_MINUTES'),
    ],

    'app/db' => [
        'host' => Environment::string('DB_HOST'),
        'port' => Environment::int('DB_PORT'),
        'socket' => Environment::string('DB_SOCKET'),
        'name' => Environment::string('DB_NAME'),
        'user' => Environment::string('DB_USER'),
        'password' => Environment::string('DB_PASSWORD'),
        'charset' => Environment::string('DB_CHARSET'),
    ],

    'app/storage' => [
        'documentRoot' => Environment::string('KNOWLEDGE_STORAGE_PATH'),
        'lockFile' => Environment::string('DOCUMENT_WORKER_LOCK_PATH'),
        'logDirectory' => '@runtime/logs',
    ],

    'app/documents' => [
        'maxUploadBytes' => Environment::int('MAX_UPLOAD_SIZE_MB') * 1024 * 1024,
        'maxImageBytes' => Environment::int('MAX_IMAGE_UPLOAD_SIZE_MB') * 1024 * 1024,
        'maxDocumentsPerKnowledgeBase' => Environment::int('MAX_DOCUMENTS_PER_KNOWLEDGE_BASE'),
        'imageMaxWidth' => Environment::int('IMAGE_MAX_WIDTH'),
        'imageMaxHeight' => Environment::int('IMAGE_MAX_HEIGHT'),
    ],

    'app/worker' => [
        'batchSize' => Environment::int('DOCUMENT_WORKER_BATCH_SIZE'),
        'maxProcessingAttempts' => Environment::int('DOCUMENT_MAX_PROCESSING_ATTEMPTS'),
        'processingTimeoutMinutes' => Environment::int('DOCUMENT_PROCESSING_TIMEOUT_MINUTES'),
        'retryBaseSeconds' => Environment::int('DOCUMENT_RETRY_BASE_SECONDS'),
        'provisionMaxAttempts' => Environment::int('AI_OPERATION_MAX_ATTEMPTS'),
        'indexPollIntervalSeconds' => Environment::int('OPENAI_INDEX_POLL_INTERVAL_SECONDS'),
    ],

    'app/chat' => [
        'model' => Environment::string('OPENAI_CHAT_MODEL'),
        'maxResults' => Environment::int('OPENAI_FILE_SEARCH_MAX_RESULTS'),
        'maxOutputTokens' => Environment::int('CHAT_MAX_OUTPUT_TOKENS'),
        'forceFileSearch' => Environment::bool('CHAT_FORCE_FILE_SEARCH'),
        'requireCitations' => Environment::bool('CHAT_REQUIRE_CITATIONS'),
        'minCitationScore' => Environment::float('CHAT_MIN_CITATION_SCORE'),
        'fallbackMessage' => Environment::string('CHAT_FALLBACK_MESSAGE'),
        'maxQuestionLength' => Environment::int('CHAT_MAX_QUESTION_LENGTH'),
        'historyMessageLimit' => Environment::int('CHAT_HISTORY_MESSAGE_LIMIT'),
        'historyCharLimit' => Environment::int('CHAT_HISTORY_CHAR_LIMIT'),
        'reasoningEffort' => Environment::string('CHAT_REASONING_EFFORT'),
        'exhaustiveMaxResults' => Environment::int('CHAT_EXHAUSTIVE_MAX_RESULTS'),
        'truncatedMessage' => Environment::string('CHAT_TRUNCATED_MESSAGE'),
    ],

    // Audio to Text. Transport only: every default, type and range lives in Environment::SPEC, and
    // nothing here interprets a value. An empty temporaryDirectory means "use @runtime/audio-to-text",
    // which `config/common/di/audio-to-text.php` resolves because an alias needs the container.
    'app/audio-to-text' => [
        'ffmpegBinary' => Environment::string('FFMPEG_BINARY'),
        'temporaryDirectory' => Environment::string('AUDIO_TRANSCRIPTION_TEMP_DIR'),
        'ffprobeBinary' => Environment::string('FFPROBE_BINARY'),
        'whisperBinary' => Environment::string('WHISPER_BINARY'),
        'whisperModel' => Environment::string('WHISPER_MODEL'),
        'maxUploadBytes' => Environment::int('AUDIO_TRANSCRIPTION_MAX_SIZE'),
        'maxDurationSeconds' => Environment::int('AUDIO_TRANSCRIPTION_MAX_DURATION'),
        'timeoutSeconds' => Environment::int('AUDIO_TRANSCRIPTION_TIMEOUT'),
        'threads' => Environment::int('AUDIO_TRANSCRIPTION_THREADS'),
        'maxQueue' => Environment::int('AUDIO_TRANSCRIPTION_MAX_QUEUE'),
        'retentionSeconds' => Environment::int('AUDIO_TRANSCRIPTION_RETENTION_SECONDS'),
        'staleAfterSeconds' => Environment::int('AUDIO_TRANSCRIPTION_STALE_AFTER'),
        'workerSleepSeconds' => Environment::int('AUDIO_TRANSCRIPTION_WORKER_SLEEP'),
    ],

    'app/audio-worker' => [
        'heartbeatSeconds' => Environment::int('AUDIO_WORKER_HEARTBEAT_SECONDS'),
        'staleAfterSeconds' => Environment::int('AUDIO_WORKER_STALE_AFTER'),
        'tickStaleAfterSeconds' => Environment::int('AUDIO_WORKER_TICK_STALE_AFTER'),
        'minAvailableMegabytes' => Environment::int('AUDIO_WORKER_MIN_AVAILABLE_MB'),
        'maxLoadPerCore' => Environment::float('AUDIO_WORKER_MAX_LOAD_PER_CORE'),
        'foreignLocks' => Environment::string('AUDIO_WORKER_FOREIGN_LOCKS'),
        'yieldToOtherWhisper' => Environment::bool('AUDIO_WORKER_YIELD_TO_OTHER_WHISPER'),
    ],

    'app/audio-diarization' => [
        'enabled' => Environment::bool('AUDIO_DIARIZATION_ENABLED'),
        'binary' => Environment::string('AUDIO_DIARIZATION_BINARY'),
        'segmentationModel' => Environment::string('AUDIO_DIARIZATION_SEGMENTATION_MODEL'),
        'embeddingModel' => Environment::string('AUDIO_DIARIZATION_EMBEDDING_MODEL'),
        'timeoutSeconds' => Environment::int('AUDIO_DIARIZATION_TIMEOUT'),
        'minConfidence' => Environment::float('AUDIO_DIARIZATION_MIN_CONFIDENCE'),
        'maxSpeakers' => Environment::int('AUDIO_DIARIZATION_MAX_SPEAKERS'),
        'boundaryToleranceMs' => Environment::int('AUDIO_DIARIZATION_BOUNDARY_TOLERANCE_MS'),
    ],

    // Transport only, as everywhere in this file: the raw keyterm string is split and sanitised where
    // the settings object is assembled, not here.
    'app/audio-deepgram' => [
        'apiKey' => Environment::string('DEEPGRAM_API_KEY'),
        'baseUrl' => Environment::string('DEEPGRAM_BASE_URL'),
        'model' => Environment::string('DEEPGRAM_MODEL'),
        'language' => Environment::string('DEEPGRAM_LANGUAGE'),
        'smartFormat' => Environment::bool('DEEPGRAM_SMART_FORMAT'),
        'numerals' => Environment::bool('DEEPGRAM_NUMERALS'),
        'timeoutSeconds' => Environment::int('DEEPGRAM_TIMEOUT'),
        'keyterms' => Environment::string('DEEPGRAM_KEYTERMS'),
    ],

    // Audio to Text — Deepgram Aura text-to-speech. A separate block from the one above because it is a
    // separate service with a separate failure mode: the transcription worker must never read this, so
    // nothing here may be folded into the block it validates at startup. Transport only, as everywhere
    // in this file — the API key is the STT block's, reused rather than duplicated.
    'app/audio-deepgram-tts' => [
        'apiKey' => Environment::string('DEEPGRAM_API_KEY'),
        'url' => Environment::string('DEEPGRAM_TTS_URL'),
        'customerModel' => Environment::string('DEEPGRAM_TTS_MODEL_CUSTOMER'),
        'agentModel' => Environment::string('DEEPGRAM_TTS_MODEL_AGENT'),
        'callerModel' => Environment::string('DEEPGRAM_TTS_MODEL_CALLER'),
        'calleeModel' => Environment::string('DEEPGRAM_TTS_MODEL_CALLEE'),
        'sampleRate' => Environment::int('DEEPGRAM_TTS_SAMPLE_RATE'),
        'maxCharactersPerRequest' => Environment::int('DEEPGRAM_TTS_MAX_CHARS'),
        'timeoutSeconds' => Environment::int('DEEPGRAM_TTS_TIMEOUT'),
        'gapMilliseconds' => Environment::int('DEEPGRAM_TTS_GAP_MS'),
        'outputFormat' => Environment::string('DEEPGRAM_TTS_OUTPUT_FORMAT'),
        'maxAttempts' => Environment::int('DEEPGRAM_TTS_MAX_ATTEMPTS'),
    ],

    'app/pdf' => [
        'minCharsPerPage' => Environment::int('PDF_MIN_TEXT_CHARS_PER_PAGE'),
        'probeMaxBytes' => Environment::int('PDF_TEXT_PROBE_MAX_BYTES'),
        'visionMaxPages' => Environment::int('PDF_VISION_MAX_PAGES'),
        'visionMaxBytes' => Environment::int('PDF_VISION_MAX_BYTES'),
    ],

    'app/openai' => [
        'apiKey' => Environment::string('OPENAI_API_KEY'),
        // Optional. Empty means the organization reporting endpoints are unavailable and the usage
        // dashboard says so, rather than falling back to the project key.
        'adminApiKey' => Environment::string('OPENAI_ADMIN_API_KEY'),
        'baseUrl' => Environment::string('OPENAI_BASE_URL'),
        'chatModel' => Environment::string('OPENAI_CHAT_MODEL'),
        'visionModel' => Environment::string('OPENAI_VISION_MODEL'),
        'profiles' => [
            // Synchronous, inside a web request: must finish well before the web server gives up.
            'chat' => [
                'connectTimeoutSeconds' => Environment::int('OPENAI_CHAT_CONNECT_TIMEOUT_SECONDS'),
                'timeoutSeconds' => Environment::int('OPENAI_CHAT_TIMEOUT_SECONDS'),
                'maxRetries' => Environment::int('OPENAI_CHAT_MAX_RETRIES'),
                'maxBackoffSeconds' => Environment::int('OPENAI_CHAT_RETRY_MAX_BACKOFF_SECONDS'),
            ],
            // Background, from cron: nothing is waiting, so patience is cheap.
            'worker' => [
                'connectTimeoutSeconds' => Environment::int('OPENAI_WORKER_CONNECT_TIMEOUT_SECONDS'),
                'timeoutSeconds' => Environment::int('OPENAI_WORKER_TIMEOUT_SECONDS'),
                'maxRetries' => Environment::int('OPENAI_WORKER_MAX_RETRIES'),
                'maxBackoffSeconds' => Environment::int('OPENAI_WORKER_RETRY_MAX_BACKOFF_SECONDS'),
            ],
            // Admin usage dashboard: a read-only sweep inside a web request, so the budget is the
            // binding constraint. ZERO retries is deliberate — one retry would make a single call cost
            // (20+5)*2+backoff, which alone exceeds the sync's whole time budget. The sync is
            // user-triggered and idempotent, so pressing Sync again is the retry.
            'usage' => [
                'connectTimeoutSeconds' => 5,
                'timeoutSeconds' => 20,
                'maxRetries' => 0,
                'maxBackoffSeconds' => 0,
            ],
        ],
        'fileSearchMaxResults' => Environment::int('OPENAI_FILE_SEARCH_MAX_RESULTS'),
        'indexPollIntervalSeconds' => Environment::int('OPENAI_INDEX_POLL_INTERVAL_SECONDS'),
        'indexPollMaxSeconds' => Environment::int('OPENAI_INDEX_POLL_MAX_SECONDS'),
        'operationMaxAttempts' => Environment::int('AI_OPERATION_MAX_ATTEMPTS'),
    ],

    'app/audio-utterance' => [
        'gapMs' => Environment::int('AUDIO_UTTERANCE_GAP_MS'),
        'maxDurationMs' => Environment::int('AUDIO_UTTERANCE_MAX_MS'),
        'softMaxDurationMs' => Environment::int('AUDIO_UTTERANCE_SOFT_MAX_MS'),
        'minDurationMs' => Environment::int('AUDIO_UTTERANCE_MIN_MS'),
    ],

    /*
     * Order58 original order items — what is LEFT of it.
     *
     * The per-order items endpoint went in Stage 7a: the Case Order response carries each order's
     * lines inside the order, so there is nothing to fetch one order at a time and nothing here
     * describes a request any more. These two are local bookkeeping that outlived it.
     */
    'app/order58-items' => [
        // How many item-sync attempts an order may carry before the ORDERS sync stops treating it as
        // due. It reads `items_attempts`, a column the removed endpoint used to write and the Case
        // Order import does not — so this now only ever sees values left behind by past runs.
        'maxAttempts' => Environment::int('ORDER58_ITEM_MAX_ATTEMPTS'),
        // When the Orders page calls a per-operation batch stalled. Local only; nothing is fetched.
        'batchStalledSeconds' => Environment::int('ORDER58_ITEM_BATCH_STALLED_SECONDS'),
    ],

    // Order58 CASE ORDER MIXED — the endpoint that replaces the orders + items pair. Transport only;
    // assembled into a CaseOrderSettings in config/common/di/order58.php.
    'app/order58-case-orders' => [
        'url' => Environment::string('ORDER58_CASE_ORDER_API_URL'),
        // An OVERRIDE, empty by default, falling back to the orders credential — the same arrangement
        // the items endpoint uses, and for the same reason: the provider has issued one token for
        // order58.com so far, and writing it into a second variable would mean two places to rotate
        // it and one of them silently going stale.
        'token' => Environment::string('ORDER58_CASE_ORDER_API_TOKEN') !== ''
            ? Environment::string('ORDER58_CASE_ORDER_API_TOKEN')
            : Environment::string('ORDER58_ORDERS_API_TOKEN'),
        'auth' => Environment::string('ORDER58_CASE_ORDER_API_AUTH'),
        'timezone' => Environment::string('ORDER58_CASE_ORDER_TIMEZONE'),
        // The three independent limits. See CaseOrderSyncPolicy for why they are not one number.
        'autoSyncEnabled' => Environment::bool('ORDER58_CASE_ORDER_AUTO_SYNC_ENABLED'),
        'minRefreshSeconds' => Environment::int('ORDER58_CASE_ORDER_MIN_REFRESH_SECONDS'),
        'minProviderGapSeconds' => Environment::int('ORDER58_CASE_ORDER_MIN_PROVIDER_GAP_SECONDS'),
        'leaseSeconds' => Environment::int('ORDER58_CASE_ORDER_LEASE_SECONDS'),
        // Which chip the Manage Orders picker opens on. Transport only; normalised in the domain.
        'manageOrdersDefaultSource' => Environment::string('MANAGE_ORDERS_DEFAULT_SOURCE'),
    ],

    // Order Testing: the demo-order mirror and the attempt window. Transport only — every value is
    // read straight from the environment SPEC and resolved in config/common/di/order-testing.php.
    'app/order-testing' => [
        'demoOrdersDir' => Environment::string('ORDER_TESTING_DEMO_ORDERS_DIR'),
        'attemptTtlMinutes' => Environment::int('ORDER_TESTING_ATTEMPT_TTL_MINUTES'),
        'scoringV2Since' => Environment::string('ORDER_SCORING_V2_SINCE'),
    ],

    // The recording-duration rule. Transport only — the formula lives in
    // App\Shared\Order58\RecordingDurationLimit, wired once in config/common/di/app-params.php.
    'app/recording-duration' => [
        'enabled' => Environment::bool('RECORDING_DURATION_FILTER_ENABLED'),
        'multiplier' => Environment::float('RECORDING_DURATION_MULTIPLIER'),
        'divisor' => Environment::float('RECORDING_DURATION_DIVISOR'),
    ],

    // Topic Management: stores a topic may not be newly saved against. Transport only — parsed in
    // App\Practice\Domain\ExcludedStoreIds, wired in config/common/di/practice.php.
    'app/practice' => [
        'topicExcludedStoreIds' => Environment::string('PRACTICE_TOPIC_EXCLUDED_STORE_IDS'),
    ],

    // AI Order Training. Transport only — read in config/common/di/training.php.
    'app/ai-training' => [
        'maxDates' => Environment::int('AI_TRAINING_SYNC_MAX_DATES'),
        'concurrency' => Environment::int('AI_TRAINING_SYNC_CONCURRENCY'),
        'openaiKey' => Environment::string('OPENAI_API_KEY'),
        'realtimeModel' => Environment::string('AI_TRAINING_REALTIME_MODEL'),
        'realtimeVoice' => Environment::string('AI_TRAINING_REALTIME_VOICE'),
        'turnDetection' => Environment::string('AI_TRAINING_TURN_DETECTION'),
        'maxCallSeconds' => Environment::int('AI_TRAINING_MAX_CALL_SECONDS'),
        'callStaleSeconds' => Environment::int('AI_TRAINING_CALL_STALE_SECONDS'),
        'realtimeBaseUrl' => Environment::string('AI_TRAINING_REALTIME_BASE_URL'),
        'silenceAskSeconds' => Environment::int('AI_TRAINING_SILENCE_ASK_SECONDS'),
        'silenceEndSeconds' => Environment::int('AI_TRAINING_SILENCE_END_SECONDS'),
        'silenceWaitSeconds' => Environment::int('AI_TRAINING_SILENCE_WAIT_SECONDS'),
        'geminiKey' => Environment::string('GEMINI_API_KEY'),
        'geminiModel' => Environment::string('AI_TRAINING_GEMINI_MODEL'),
        'geminiVoice' => Environment::string('AI_TRAINING_GEMINI_VOICE'),
        'geminiLanguage' => Environment::string('AI_TRAINING_GEMINI_LANGUAGE'),
        'geminiThinkingLevel' => Environment::string('AI_TRAINING_GEMINI_THINKING_LEVEL'),
        'geminiStartSensitivity' => Environment::string('AI_TRAINING_GEMINI_START_SENSITIVITY'),
        'geminiEndSensitivity' => Environment::string('AI_TRAINING_GEMINI_END_SENSITIVITY'),
        'geminiSilenceMs' => Environment::int('AI_TRAINING_GEMINI_SILENCE_MS'),
        'typingPauseMs' => Environment::int('AI_TRAINING_TYPING_PAUSE_MS'),
        'recordingEnabled' => Environment::bool('AI_TRAINING_RECORDING_ENABLED'),
        'recordingInterval' => Environment::int('AI_TRAINING_RECORDING_INTERVAL'),
        'recordingDir' => Environment::string('AI_TRAINING_RECORDING_DIR'),
        'recordingMaxMb' => Environment::int('AI_TRAINING_RECORDING_MAX_MB'),
        'recordingRetentionDays' => Environment::int('AI_TRAINING_RECORDING_RETENTION_DAYS'),
        'geminiBaseUrl' => Environment::string('GEMINI_API_BASE_URL'),
        'geminiWebSocketUrl' => Environment::string('GEMINI_WEBSOCKET_URL'),
    ],

    // AI Training Reports (read-only): the performance bands and the sample size they need.
    'app/ai-training-reports' => [
        'bands' => Environment::string('AI_TRAINING_REPORT_BANDS'),
        'minCompleted' => Environment::int('AI_TRAINING_REPORT_MIN_COMPLETED'),
    ],

    'app/order58' => [
        'baseUrl' => Environment::string('ORDER58_API_BASE_URL'),
        'token' => Environment::string('ORDER58_API_TOKEN'),
        'connectTimeoutSeconds' => Environment::int('ORDER58_API_CONNECT_TIMEOUT_SECONDS'),
        'timeoutSeconds' => Environment::int('ORDER58_API_TIMEOUT_SECONDS'),
        'maxRetries' => Environment::int('ORDER58_API_MAX_RETRIES'),
        'maxBackoffSeconds' => Environment::int('ORDER58_API_RETRY_MAX_BACKOFF_SECONDS'),
        'pageSize' => Environment::int('ORDER58_API_PAGE_SIZE'),
        'syncMaxAttempts' => Environment::int('ORDER58_SYNC_MAX_ATTEMPTS'),
        'pagesPerRun' => Environment::int('ORDER58_SYNC_PAGES_PER_RUN'),
        'recordingImportEnabled' => Environment::bool('ORDER58_RECORDING_IMPORT_ENABLED'),
        'recordingImportMaxAttempts' => Environment::int('ORDER58_RECORDING_IMPORT_MAX_ATTEMPTS'),
        'recordingImportMinAvailableMb' => Environment::int('ORDER58_IMPORT_MIN_AVAILABLE_MB'),
        'recordingImportMaxLoadPerCore' => Environment::float('ORDER58_IMPORT_MAX_LOAD_PER_CORE'),
        // Case Order recordings, streamed on demand. See RecordingStreamSettings.
        'recordingStreamMaxConcurrent' => Environment::int('ORDER58_RECORDING_STREAM_MAX_CONCURRENT'),
        'recordingStreamSource' => Environment::string('ORDER58_RECORDING_STREAM_SOURCE'),
        // Measuring each recording's duration once. See MeasureRecordingDurationsCommand.
        'recordingDurationBatch' => Environment::int('ORDER58_RECORDING_DURATION_BATCH'),
        'recordingDurationPauseMs' => Environment::int('ORDER58_RECORDING_DURATION_PAUSE_MS'),
        'recordingDurationRunSeconds' => Environment::int('ORDER58_RECORDING_DURATION_RUN_SECONDS'),
        'recordingDurationMaxAttempts' => Environment::int('ORDER58_RECORDING_DURATION_MAX_ATTEMPTS'),
        'recordingDurationRetryMinutes' => Environment::int('ORDER58_RECORDING_DURATION_RETRY_MINUTES'),
        'showStoreProfileDocuments' => Environment::bool('ORDER58_SHOW_STORE_PROFILE_DOCUMENTS'),
        // Which rows the store order listings draw. Display only; resolved into an OrderListingMode
        // in config/common/di/audio-to-text.php, because that is the module whose query it decides.
        'caseOrderPrimary' => Environment::bool('ORDER58_CASE_ORDER_PRIMARY'),
        // Orders API (a separate Order58 API; see Order58\Client\Orders\HttpOrderDataClient).
        'ordersUrl' => Environment::string('ORDER58_ORDERS_API_URL'),
        'ordersToken' => Environment::string('ORDER58_ORDERS_API_TOKEN'),
        'ordersConnectTimeoutSeconds' => Environment::int('ORDER58_ORDERS_CONNECT_TIMEOUT_SECONDS'),
        'ordersTimeoutSeconds' => Environment::int('ORDER58_ORDERS_TIMEOUT_SECONDS'),
        'ordersMaxResponseMb' => Environment::int('ORDER58_ORDERS_MAX_RESPONSE_MB'),
        // The item endpoint of the same API, used by AI Order Training. Empty derives it — see Environment.
        'itemsUrl' => Environment::string('ORDER58_ITEM_API_URL'),
        'itemMaxAttempts' => Environment::int('ORDER58_ITEM_MAX_ATTEMPTS'),

        // The Receipt endpoint of the same API. Its own URL and its own token on purpose: one
        // endpoint, one credential, one place to rotate it — so a leaked receipt token can be revoked
        // without taking the nightly order sync down with it.
        'receiptUrl' => Environment::string('ORDER58_RECEIPT_API_URL'),
        'receiptToken' => Environment::string('ORDER58_RECEIPT_API_TOKEN'),
        'receiptConnectTimeoutSeconds' => Environment::int('ORDER58_RECEIPT_CONNECT_TIMEOUT_SECONDS'),
        'receiptTimeoutSeconds' => Environment::int('ORDER58_RECEIPT_TIMEOUT_SECONDS'),
        'receiptMaxResponseMb' => Environment::int('ORDER58_RECEIPT_MAX_RESPONSE_MB'),
        'ordersDeadlineSeconds' => Environment::int('ORDER58_ORDERS_DEADLINE_SECONDS'),
        // Fallback credential validation (a separate Order58 API; see Order58ValidateCredentials).
        'validateUrl' => Environment::string('ORDER58_VALIDATE_API_URL'),
        'validateToken' => Environment::string('ORDER58_VALIDATE_API_TOKEN'),
        'validateConnectTimeoutSeconds' => Environment::int('ORDER58_VALIDATE_CONNECT_TIMEOUT_SECONDS'),
        'validateTimeoutSeconds' => Environment::int('ORDER58_VALIDATE_TIMEOUT_SECONDS'),
    ],

    'app/usage' => [
        // Wall clock a single sync may spend calling the provider. Checked before every call, so the
        // worst case is this budget plus one in-flight call (25s) — well inside the web-server timeout.
        'budgetSeconds' => 45,
        'throttleSeconds' => 10,
        'snapshotFile' => '@runtime/cache/openai-usage-dashboard.json',
        // A stable path: locking the per-write temporary file would never make two syncs contend.
        'lockFile' => '@runtime/cache/openai-usage-dashboard.lock',
        'attemptFile' => '@runtime/cache/openai-usage-dashboard.attempt.json',
    ],

    'yiisoft/aliases' => [
        'aliases' => require __DIR__ . '/aliases.php',
    ],

    'yiisoft/view' => [
        'basePath' => null,
        'parameters' => [
            'assetManager' => Reference::to(AssetManager::class),
            'applicationParams' => Reference::to(ApplicationParams::class),
            'aliases' => Reference::to(Aliases::class),
            'urlGenerator' => Reference::to(UrlGeneratorInterface::class),
            'currentRoute' => Reference::to(CurrentRoute::class),
            // Request-scoped services the shared layouts read: who is signed in, and one-shot
            // notifications. Resolved per request, so on a public page currentAdmin is simply empty.
            'currentAdmin' => Reference::to(CurrentAdmin::class),
            'currentAgent' => Reference::to(CurrentAgent::class),
            // An administrator's "Login as User", for the banner both layouts draw while it lasts.
            'impersonation' => Reference::to(CurrentImpersonation::class),
            'flash' => Reference::to(FlashMessages::class),
        ],
    ],

    'yiisoft/yii-view-renderer' => [
        'viewPath' => null,
        'layout' => '@src/Web/Shared/Layout/Main/layout.php',
        'injections' => [
            Reference::to(CsrfViewInjection::class),
        ],
    ],
];
