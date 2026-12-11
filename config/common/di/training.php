<?php

declare(strict_types=1);

use App\Training\Application\SyncSettings;
use App\Training\Application\Voice\GeminiLiveConnector;
use App\Training\Application\Voice\OpenAiRealtimeProvider;
use App\Training\Application\Voice\VoiceProviders;
use App\Training\Client\HttpOriginalOrderClient;
use App\Training\Client\OriginalOrderApiSettings;
use App\Training\Client\OriginalOrderClientInterface;
use App\Training\Domain\OriginalOrderRepositoryInterface;
use App\Training\Domain\SyncJobRepositoryInterface;
use App\Training\Domain\TrainingOrderReaderInterface;
use App\Training\Domain\TrainingStoreReaderInterface;
use App\Training\Infrastructure\DbOriginalOrderRepository;
use App\Training\Infrastructure\DbSyncJobRepository;
use App\Training\Infrastructure\DbTrainingOrderReader;
use App\Training\Infrastructure\DbTrainingStoreReader;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface as GuzzleClientInterface;
use GuzzleHttp\Psr7\HttpFactory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Definitions\DynamicReference;
use Yiisoft\Definitions\Reference;

/**
 * AI Order Training.
 *
 * The Original Order endpoints are called with the EXISTING Orders API configuration
 * (`app/order58` → `ORDER58_ORDERS_*`, plus `ORDER58_ITEM_MAX_ATTEMPTS`); only the training limits are
 * its own (`app/ai-training`). Nothing here changes a binding another module uses.
 *
 * @var array $params
 */

$psr7 = new HttpFactory();
$o58 = $params['app/order58'];
$training = $params['app/ai-training'];

return [
    OriginalOrderRepositoryInterface::class => DbOriginalOrderRepository::class,
    SyncJobRepositoryInterface::class => DbSyncJobRepository::class,
    TrainingOrderReaderInterface::class => DbTrainingOrderReader::class,
    TrainingStoreReaderInterface::class => DbTrainingStoreReader::class,

    OriginalOrderApiSettings::class => DynamicReference::to(static fn(): OriginalOrderApiSettings => new OriginalOrderApiSettings(
        listUrl: (string) $o58['ordersUrl'],
        token: (string) $o58['ordersToken'],
        itemsUrl: (string) $o58['itemsUrl'],
        connectTimeoutSeconds: (int) $o58['ordersConnectTimeoutSeconds'],
        timeoutSeconds: (int) $o58['ordersTimeoutSeconds'],
        maxResponseBytes: (int) $o58['ordersMaxResponseMb'] * 1048576,
    )),

    OriginalOrderClientInterface::class => [
        'class' => HttpOriginalOrderClient::class,
        '__construct()' => [
            'httpClient' => DynamicReference::to(static fn(): GuzzleClientInterface => new GuzzleClient([
                'connect_timeout' => (int) $o58['ordersConnectTimeoutSeconds'],
                'timeout' => (int) $o58['ordersTimeoutSeconds'],
                'http_errors' => false,
                // No `stream` default: item requests must run on curl's multi handler (parallel, kept-alive
                // connections). The list request asks for a stream itself, to read it in bounded chunks.
                'verify' => true,
                // The token travels in a header; it must never be carried to a host nobody chose.
                'allow_redirects' => false,
            ])),
            'requestFactory' => DynamicReference::to(static fn(): RequestFactoryInterface => $psr7),
            'streamFactory' => DynamicReference::to(static fn(): StreamFactoryInterface => $psr7),
        ],
    ],

    SyncSettings::class => DynamicReference::to(static fn(): SyncSettings => new SyncSettings(
        maxDates: (int) $training['maxDates'],
        concurrency: (int) $training['concurrency'],
        maxAttempts: (int) $o58['itemMaxAttempts'],
    )),

    App\Training\Application\Session\RealtimeConnector::class => [
        '__construct()' => [
            'http' => DynamicReference::to(static fn(): GuzzleClientInterface => new GuzzleClient(['verify' => true, 'allow_redirects' => false])),
            'apiKey' => (string) $training['openaiKey'],
            'model' => (string) $training['realtimeModel'],
            'voice' => (string) $training['realtimeVoice'],
            'turnDetection' => (string) ($training['turnDetection'] ?? 'semantic_high'),
            'baseUrl' => (string) ($training['realtimeBaseUrl'] ?? 'https://api.openai.com/v1'),
        ],
    ],
    // The AI customer's voice providers, in display order — the first (OpenAI) is the default. Each new attempt
    // records the provider, model and voice it was created with; its calls always use those.
    GeminiLiveConnector::class => [
        '__construct()' => [
            'http' => DynamicReference::to(static fn(): GuzzleClientInterface => new GuzzleClient(['verify' => true, 'allow_redirects' => false])),
            'apiKey' => (string) ($training['geminiKey'] ?? ''),
            'model' => (string) ($training['geminiModel'] ?? 'gemini-4-live'),
            'voice' => (string) ($training['geminiVoice'] ?? 'Kore'),
            'language' => (string) ($training['geminiLanguage'] ?? 'en-US'),
            'thinkingLevel' => (string) ($training['geminiThinkingLevel'] ?? 'MINIMAL'),
            'baseUrl' => (string) ($training['geminiBaseUrl'] ?? 'https://generativelanguage.googleapis.com'),
            'webSocketUrl' => (string) ($training['geminiWebSocketUrl'] ?? ''),
            'maxCallSeconds' => (int) $training['maxCallSeconds'],
            'startSensitivity' => (string) ($training['geminiStartSensitivity'] ?? ''),
            'endSensitivity' => (string) ($training['geminiEndSensitivity'] ?? ''),
            'silenceDurationMs' => (int) ($training['geminiSilenceMs'] ?? 0),
        ],
    ],
    // The Gemini WebSocket must be allowed by the content-security policy on the AI Order Training pages
    // (only there, and only when Gemini is configured). OpenAI's WebRTC media is not governed by connect-src.
    App\Shared\Web\Middleware\SecurityHeadersMiddleware::class => [
        '__construct()' => [
            'aiTrainingConnectSources' => (string) ($training['geminiKey'] ?? '') !== ''
                ? [GeminiLiveConnector::socketOrigin(GeminiLiveConnector::socketUrl(
                    (string) ($training['geminiBaseUrl'] ?? 'https://generativelanguage.googleapis.com'),
                    (string) ($training['geminiWebSocketUrl'] ?? ''),
                ))]
                : [],
        ],
    ],
    VoiceProviders::class => static fn(OpenAiRealtimeProvider $openai, GeminiLiveConnector $gemini): VoiceProviders => new VoiceProviders([$openai, $gemini]),
    // Training call recordings: which attempts (every Nth of a person) and where the private files go. The directory
    // may be an alias (`@runtime/...`); ffmpeg/ffprobe are the binaries the Audio to Text module already uses.
    App\Training\Domain\CallRecordingPolicy::class => [
        '__construct()' => [
            'enabled' => (bool) ($training['recordingEnabled'] ?? false),
            'interval' => (int) ($training['recordingInterval'] ?? 5),
        ],
    ],
    App\Training\Infrastructure\CallRecordingStore::class => [
        '__construct()' => [
            'directory' => DynamicReference::to(
                static fn(Aliases $aliases): string => $aliases->get((string) ($training['recordingDir'] ?? '@runtime/ai-training-recordings')),
            ),
            'ffmpegBinary' => (string) ($params['app/audio-to-text']['ffmpegBinary'] ?? '/usr/bin/ffmpeg'),
            'ffprobeBinary' => (string) ($params['app/audio-to-text']['ffprobeBinary'] ?? '/usr/bin/ffprobe'),
        ],
    ],
    App\Training\Console\PruneCallRecordingsCommand::class => [
        '__construct()' => ['retentionDays' => (int) ($training['recordingRetentionDays'] ?? 0)],
    ],
    App\Training\Web\SessionController::class => [
        '__construct()' => [
            'recordingPolicy' => Reference::to(App\Training\Domain\CallRecordingPolicy::class),
            'recordingMaxBytes' => max(1, (int) ($training['recordingMaxMb'] ?? 50)) * 1048576,
            'maxCallSeconds' => (int) $training['maxCallSeconds'],
            'silenceAskSeconds' => (int) $training['silenceAskSeconds'],
            'silenceEndSeconds' => (int) $training['silenceEndSeconds'],
            'silenceWaitSeconds' => (int) ($training['silenceWaitSeconds'] ?? 60),
            'callStaleSeconds' => (int) ($training['callStaleSeconds'] ?? 120),
            'typingPauseMs' => (int) ($training['typingPauseMs'] ?? 3000),
        ],
    ],
    App\Training\Web\IndexAction::class => [
        '__construct()' => ['callStaleSeconds' => (int) ($training['callStaleSeconds'] ?? 120)],
    ],
    App\Training\Web\ResultsController::class => [
        '__construct()' => ['callStaleSeconds' => (int) ($training['callStaleSeconds'] ?? 120)],
    ],

    App\Training\Application\OriginalOrderSyncRunner::class => [
        '__construct()' => ['settings' => Reference::to(SyncSettings::class)],
    ],
    App\Training\Application\OriginalOrderSyncService::class => [
        '__construct()' => ['settings' => Reference::to(SyncSettings::class)],
    ],
];
