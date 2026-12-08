<?php

declare(strict_types=1);

use App\Training\Application\SyncSettings;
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
    App\Training\Web\SessionController::class => [
        '__construct()' => [
            'maxCallSeconds' => (int) $training['maxCallSeconds'],
            'silenceAskSeconds' => (int) $training['silenceAskSeconds'],
            'silenceEndSeconds' => (int) $training['silenceEndSeconds'],
            'callStaleSeconds' => (int) ($training['callStaleSeconds'] ?? 120),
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
