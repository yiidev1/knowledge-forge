<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\OrderTesting\Application\DemoOrderDirectory;
use App\OrderTesting\Application\DemoOrderSyncService;
use App\OrderTesting\Application\TestAttemptService;
use App\OrderTesting\Domain\TestActorInterface;
use App\OrderTesting\Domain\TestAttemptRepositoryInterface;
use App\OrderTesting\Infrastructure\DbDemoOrderRepository;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Infrastructure\Db\DbDateTime;
use App\Shared\Web\Actor\CurrentActor;
use App\Training\Application\AttemptOwnership;
use App\Shared\Web\Actor\PracticeStoreScope;
use App\Shared\Web\Flash\FlashMessages;
use App\Shared\Web\Support\FormData;
use App\Shared\Web\Support\Redirect;
use App\Training\Application\PracticeReadiness;
use App\Training\Application\Prompt\CustomerPrompt;
use App\Training\Application\Session\EndCallContext;
use App\Training\Domain\CallRecordingPolicy;
use App\Training\Infrastructure\DbCallRecordingRepository;
use App\Training\Application\Session\ExpectedOrderReader;
use App\Training\Application\Session\RealtimeConnector;
use App\Training\Application\Session\PracticeOrderMatcher;
use App\Training\Application\Session\ReadBackCheck;
use App\Training\Application\Session\TrainingScorer;
use App\Training\Application\Voice\CallMetrics;
use App\Training\Application\Voice\GeminiLiveConnector;
use App\Training\Application\Voice\VoiceProviderInterface;
use App\Training\Application\Voice\VoiceProviders;
use App\Training\Domain\OrderSource;
use App\Training\Domain\OrderTypeLabel;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingOrderReaderInterface;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use App\Training\Infrastructure\DbTrainingPreferenceRepository;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Session\SessionInterface;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function array_filter;
use function array_slice;
use function array_values;
use function basename;
use function count;
use function ctype_digit;
use function filemtime;
use function glob;
use function intdiv;
use function str_contains;
use function is_array;
use function is_string;
use function json_decode;
use function strlen;
use function max;
use function mb_substr;
use function min;
use function sprintf;
use function str_starts_with;
use function trim;

/**
 * The AI Order Training session: start it, the page, the voice call and its two tools, Practice Order,
 * Finish and Cancel. Mounted twice — staff and agent — with the same rules; the route name says which.
 *
 * Every endpoint below `page` acts on ONE attempt, and only its owner may drive it. An agent only ever
 * reaches attempts that are theirs on a store their scope admits; a changed id in the URL is a 404.
 */
final readonly class SessionController
{
    /** One part of a recorded call (a few seconds of Opus audio is a few tens of kB; generous for slow devices). */
    private const RECORDING_PART_MAX_BYTES = 4194304;

    private const MAX_CONNECTS = 12;

    public function __construct(
        private WebViewRenderer $viewRenderer,
        private CurrentRoute $currentRoute,
        private CurrentActor $actor,
        private TestActorInterface $testActor,
        private PracticeStoreScope $scope,
        private TrainingOrderReaderInterface $orders,
        private ExpectedOrderReader $expectedOrders,
        private DbTrainingAttemptRepository $attempts,
        private VoiceProviders $providers,
        private DbTrainingPreferenceRepository $preferences,
        private FlashMessages $flash,
        private TestAttemptService $practiceAttempts,
        private DemoOrderSyncService $demoSync,
        private TrainingScorer $scorer,
        private PracticeOrderMatcher $matcher,
        private ClockInterface $clock,
        private SessionInterface $session,
        private JsonResponder $json,
        private Redirect $redirect,
        private ResponseFactoryInterface $responseFactory,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
        private DemoOrderDirectory $demoDirectory,
        private TestAttemptRepositoryInterface $practiceAttemptRows,
        private DbCallRecordingRepository $recordings,
        private int $maxCallSeconds = 600,
        private int $silenceAskSeconds = 25,
        private int $silenceEndSeconds = 20,
        private int $callStaleSeconds = TrainingAttempt::CALL_STALE_SECONDS,
        private int $silenceWaitSeconds = 60,
        private int $typingPauseMs = 3000,
        private CustomerPrompt $prompts = new CustomerPrompt(),
        private CallRecordingPolicy $recordingPolicy = new CallRecordingPolicy(),
        private int $recordingMaxBytes = 52428800,
    ) {}

    /** POST …/order/{source}/{sourceId}/{orderId}/train — create or resume, then open the session. */
    public function start(ServerRequestInterface $request): ResponseInterface
    {
        $surface = $this->surface();
        $source = OrderSource::ofOrder((string) $this->currentRoute->getArgument('source'));
        $accountId = (int) $this->currentRoute->getArgument('sourceId');
        $orderId = (int) $this->currentRoute->getArgument('orderId');
        $order = $source === null ? null : $this->orders->find($source, $accountId, $orderId, $surface->agentScope);

        $json = str_contains($request->getHeaderLine('Accept'), 'application/json');

        if ($order === null || $source === null) {
            return $json ? $this->json->json(404, ['error' => 'This order is not available.']) : $this->notFound();
        }

        if (!PracticeReadiness::of($order)->isReady()) {
            return $json ? $this->json->json(422, ['error' => 'This order is not ready for training.']) : $this->redirect->toRoute($surface->indexRoute);
        }

        $seed = $this->testActor->initiatorType()->value . $this->testActor->initiatorId() . $orderId . DbDateTime::format($this->clock->now());
        $built = $this->expectedOrders->read($source, $accountId, $orderId, $seed);

        if ($built === null || $built['expected']['items'] === []) {
            return $json ? $this->json->json(422, ['error' => 'This order has no items to practise.']) : $this->redirect->toRoute($surface->indexRoute);
        }

        // The AI voice provider: a NEW attempt (or a draft whose call never connected) takes the person's
        // current choice; an attempt whose call has connected keeps its own provider and model for good.
        $actorType = $this->testActor->initiatorType()->value;
        $actorId = $this->testActor->initiatorId();
        $types = AttemptOwnership::typesFor($this->testActor->initiatorType());
        $open = $this->attempts->openAttempt($source->value, $accountId, $orderId, $types, $actorId);
        $chosen = $this->providers->preferred($this->preferences->providerFor($actorType, $actorId));
        $keepsOwn = $open !== null && $open->callStartedAt !== null;

        if (!$keepsOwn && !$chosen->isConfigured()) {
            // Never another provider instead: that would invalidate any comparison between them.
            $message = sprintf('%s is selected in Setting AI Tool but is not configured on this server. Choose another AI provider there, or ask your administrator.', $chosen->label());
            $this->logger->warning('AI training provider not configured.', ['reason' => 'ai_training_provider_unconfigured', 'provider' => $chosen->id()]);

            if ($json) {
                return $this->json->json(422, ['error' => $message]);
            }
            $this->flash->error($message);

            return $this->redirect->toRoute($surface->indexRoute);
        }

        $attempt = $this->attempts->openOrCreate(
            $source->value,
            $accountId,
            $orderId,
            $actorType,
            $actorId,
            $this->actor->displayName(),
            $built['expected'],
            $built['scenario'],
            $this->clock->now(),
            $types,
            $chosen->id(),
            $chosen->model(),
            $chosen->voice(),
        );

        if (!$keepsOwn && $attempt->callStartedAt === null && !self::uses($attempt, $chosen)) {
            $this->attempts->adoptProvider($attempt->id, $chosen->id(), $chosen->model(), $chosen->voice(), $this->clock->now());
            $attempt = $this->attempts->find($attempt->publicId) ?? $attempt;
        }

        $attempt = $this->settled($attempt);

        if ($json) {
            // The floating AI Customer panel: the same session, described for the script that draws it.
            return $this->json->json(200, [
                'attemptId' => $attempt->publicId,
                'status' => $attempt->status,
                // Where the session is (READY = a draft, nothing counted yet) and how many calls it had, so a
                // resumed panel says "Call Again" — never that an old call is still live.
                'stage' => $attempt->stage($this->clock->now(), $this->callStaleSeconds),
                'calls' => (int) ($attempt->state['connects'] ?? 0),
                // The reader's completed results on this order, so the listing row can offer Start New Training.
                'results' => $this->attempts->trainingStatesFor([[$source->value, $accountId, $orderId]], AttemptOwnership::typesFor($this->testActor->initiatorType()), $this->testActor->initiatorId())[$source->value . '|' . $accountId . '|' . $orderId]['results'] ?? 0,
                'storeName' => $order->storeName !== '' ? $order->storeName : 'Store #' . $accountId,
                'orderNumber' => $orderId,
                'orderTypeLabel' => OrderTypeLabel::label($order->type),
                'urls' => $this->sessionUrls($surface, $attempt),
                'limits' => $this->limits(),
                // The attempt's own provider (the server decides; the panel only picks its transport from it).
                'provider' => $this->providerView($attempt),
            ]);
        }

        return $this->redirect->toRoute($surface->sessionRoute, ['attemptId' => $attempt->publicId]);
    }

    /** Whether the attempt already records exactly this provider, model and voice. */
    private static function uses(TrainingAttempt $attempt, VoiceProviderInterface $provider): bool
    {
        return $attempt->aiProvider === $provider->id() && $attempt->aiModel === $provider->model() && $attempt->aiVoice === $provider->voice();
    }

    /**
     * The attempt's provider as the page shows it. No key, no token — only names.
     *
     * @return array{id: string, label: string, model: string, voice: string, configured: bool}
     */
    private function providerView(TrainingAttempt $attempt): array
    {
        $provider = $this->providers->forAttempt($attempt);

        return [
            'id' => $attempt->aiProvider,
            'label' => $provider?->label() ?? $attempt->aiProvider,
            'model' => $attempt->aiModel ?? ($provider?->model() ?? ''),
            'voice' => $attempt->aiVoice ?? ($provider?->voice() ?? ''),
            'configured' => $provider?->isConfigured() ?? false,
        ];
    }

    /** @return array<string, string> */
    private function sessionUrls(TrainingSurface $surface, TrainingAttempt $attempt): array
    {
        $url = fn(string $suffix): string => $this->urlGenerator->generate($surface->sessionRoute . $suffix, ['attemptId' => $attempt->publicId]);

        return [
            'page' => $url(''),
            'connect' => $url('.connect'),
            'tool' => $url('.tool'),
            'callDone' => $url('.call-done'),
            'practice' => $url('.practice'),
            'finish' => $url('.finish'),
            'cancel' => $url('.cancel'),
            'status' => $url('.status'),
            'heartbeat' => $url('.heartbeat'),
            // Recorded calls are sent here (agents and trainees only; see CallRecordingPolicy).
            'recording' => $surface->agentScope ? $url('.recording') : '',
            'recordingFinish' => $surface->agentScope ? $url('.recording.finish') : '',
            'result' => $this->urlGenerator->generate($surface->resultRoute, ['attemptId' => $attempt->publicId]),
            'back' => $this->urlGenerator->generate($surface->indexRoute),
        ];
    }

    /** @return array<string, int> */
    private function limits(): array
    {
        return [
            'maxCallSeconds' => $this->maxCallSeconds,
            'silenceAskSeconds' => $this->silenceAskSeconds,
            'silenceEndSeconds' => $this->silenceEndSeconds,
            // After the employee asks the customer to hold on: a longer silence before "are you still there?".
            'silenceWaitSeconds' => max($this->silenceAskSeconds, $this->silenceWaitSeconds),
            // A live call's heartbeat interval: a quarter of the stale limit, at most 20 s.
            'heartbeatSeconds' => max(3, min(20, intdiv($this->callStaleSeconds, 4))),
            // A delivery address given in parts: the employee's typing time after each part (wait_for_typing; 0 = off).
            'typingPauseMs' => max(0, $this->typingPauseMs),
        ];
    }

    /**
     * The attempt with a disconnected call closed (crash, closed browser, lost network): its saved
     * conversation kept, the attempt left open — so Resume shows Call Again, never a phantom live call.
     */
    private function settled(TrainingAttempt $attempt): TrainingAttempt
    {
        if ($attempt->callStatus === 'IN_CALL' && $this->attempts->settleStaleCall($attempt->id, $this->clock->now(), $this->callStaleSeconds)) {
            return $this->attempts->find($attempt->publicId) ?? $attempt;
        }

        return $attempt;
    }

    /**
     * GET …/status — the floating panel's light check, every 10 s while it is open: the attempt's state and
     * the names of demo-order files for THIS original order that appeared since this practice opened.
     *
     * Only file names are looked at — no file is read, nothing is imported, Order58 is not asked. A name is
     * merely a reason to run the existing Finish once; whether that order is this trainee's is decided
     * there, by the existing import and match, exactly as when Finish is pressed.
     */
    public function status(): ResponseInterface
    {
        $attempt = $this->owned();

        if ($attempt === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $this->session->close();
        $files = $this->submittedPracticeOrders($attempt);

        return $this->json->json(200, ['status' => $attempt->status, 'callStatus' => $attempt->callStatus, 'files' => array_slice($files, 0, 20)]);
    }

    /**
     * The Practice Order files the trainee has submitted for this attempt's order since its practice started — the
     * only authoritative sign that the order was placed (Order58's cart is not visible to this application).
     *
     * @return list<string>
     */
    private function submittedPracticeOrders(TrainingAttempt $attempt): array
    {
        $files = [];

        if ($attempt->isOpen() && $attempt->practiceAttemptId !== null) {
            $practice = $this->practiceAttemptRows->byIds([$attempt->practiceAttemptId])[$attempt->practiceAttemptId] ?? null;
            $directory = $this->demoDirectory->resolve();

            if ($practice !== null && $directory->isUsable() && $directory->path !== null) {
                // A little slack for clock skew between the listener's machine and this one.
                $since = $practice->startedAt->getTimestamp() - 120;

                foreach (glob($directory->path . '/' . $attempt->sourceOrderId . '-*.json') ?: [] as $file) {
                    $mtime = @filemtime($file);

                    if ($mtime !== false && $mtime >= $since) {
                        $files[] = basename($file);
                    }
                }
            }
        }

        return $files;
    }

    /** GET …/session/{attemptId} — the training page. */
    public function page(): ResponseInterface
    {
        $surface = $this->surface();
        $attempt = $this->owned();

        if ($attempt === null) {
            return $this->notFound();
        }

        $attempt = $this->settled($attempt);
        $order = $this->orders->find($attempt->source, $attempt->accountId, $attempt->sourceOrderId, $surface->agentScope);

        return $this->viewRenderer
            ->withLayout($surface->layout)
            ->render(__DIR__ . '/session', [
                'surface' => $surface,
                'attempt' => $attempt,
                'storeName' => $order?->storeName ?? ('Store #' . $attempt->accountId),
                'urls' => $this->sessionUrls($surface, $attempt),
                'limits' => $this->limits(),
                'voiceReady' => $this->providers->forAttempt($attempt)?->isConfigured() ?? false,
                'provider' => $this->providerView($attempt),
            ]);
    }

    /**
     * POST …/connect — one call of the attempt, through the attempt's OWN provider (whatever the setting says
     * now): OpenAI gets the browser's WebRTC offer and answers it; Gemini answers with a short-lived locked token
     * for its WebSocket. No credential leaves this server.
     */
    public function connect(ServerRequestInterface $request): ResponseInterface
    {
        $attempt = $this->owned(mustBeOpen: true);

        if ($attempt === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $connects = (int) ($attempt->state['connects'] ?? 0);

        if ($connects >= self::MAX_CONNECTS) {
            return $this->json->json(429, ['error' => 'Too many calls for this training session. Start a new training.']);
        }

        $provider = $this->providers->forAttempt($attempt);

        if ($provider === null || !$provider->isConfigured()) {
            return $this->json->json(422, ['error' => sprintf('This training uses %s, which is not configured on this server. Ask your administrator, or start a new training with another AI provider.', $provider?->label() ?? $attempt->aiProvider)]);
        }

        $offer = (string) $request->getBody();
        $rejected = $provider->rejects($offer);

        if ($rejected !== null) {
            return $this->json->json(422, ['error' => $rejected]);
        }

        // The browser's own previous call, if it is replacing it (a call-done that may not have arrived yet).
        $replacesHeader = trim($request->getHeaderLine('X-Replaces-Call'));
        $replaces = ctype_digit($replacesHeader) ? (int) $replacesHeader : null;
        $now = $this->clock->now();

        // Checked BEFORE the paid provider request: another window's live call is never doubled.
        if ($this->attempts->callBlocked($attempt, $now, $this->callStaleSeconds, $replaces)) {
            return $this->json->json(409, ['error' => 'A call for this training is already running in another window. End it there, or wait a moment and press Call Again.']);
        }

        $this->session->close();

        try {
            /** @var array<string, mixed> $scenario */
            $scenario = $attempt->scenario;
            $answer = $provider->connect($scenario, $attempt->aiModel ?? $provider->model(), $attempt->aiVoice ?? $provider->voice(), $offer);
        } catch (RuntimeException $e) {
            $this->logger->warning('AI training call could not connect.', ['reason' => 'ai_training_connect_failed', 'provider' => $provider->id(), 'error_class' => $e::class]);

            return $this->json->json(502, ['error' => $e->getMessage() . ' Try again in a moment.']);
        }

        // The first connected call starts (and counts) the attempt; every call gets its own number.
        $marked = $this->attempts->markCallConnected($attempt->id, $this->clock->now(), $this->callStaleSeconds, $replaces, $answer->promptVersion, $this->recordingPolicy);

        if (!$marked['ok']) {
            return $marked['reason'] === 'busy'
                ? $this->json->json(409, ['error' => 'A call for this training is already running in another window. End it there, or wait a moment and press Call Again.'])
                : $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        return $this->responseFactory->createResponse(200)
            ->withHeader('Content-Type', $answer->contentType)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Call', (string) $marked['call'])
            // This call is recorded (its attempt was selected — see CallRecordingPolicy): the page records both sides.
            ->withHeader('X-Recording', $marked['recording'] && $this->surface()->agentScope ? '1' : '0')
            ->withBody(\GuzzleHttp\Psr7\Utils::streamFor($answer->body));
    }

    /**
     * POST /agent/ai-training/session/{attemptId}/recording?call=N&part=M — the next part of a recorded call, as the
     * page's recorder produced it (audio/webm, a few seconds each). Only for the person's own attempt that was selected
     * for recording, for a call it really had; parts are applied once and in order ({@see DbCallRecordingRepository}).
     * Accepted after Finish too: the last part of a call may arrive after the order was found.
     */
    public function recording(ServerRequestInterface $request): ResponseInterface
    {
        $attempt = $this->owned();
        $query = $request->getQueryParams();
        $rawCall = $query['call'] ?? null;
        $rawPart = $query['part'] ?? null;
        $call = is_string($rawCall) && ctype_digit($rawCall) ? (int) $rawCall : 0;
        $part = is_string($rawPart) && ctype_digit($rawPart) ? (int) $rawPart : -1;

        if ($attempt === null || !$this->surface()->agentScope || !$attempt->recordingSelected || !$this->recordingPolicy->enabled) {
            return $this->json->json(404, ['error' => 'This call is not recorded.']);
        }

        if ($call < 1 || $call > (int) ($attempt->state['connects'] ?? 0) || $part < 0 || $part > 100000) {
            return $this->json->json(422, ['error' => 'Unknown call or part.']);
        }

        $bytes = (string) $request->getBody();

        if ($bytes === '' || strlen($bytes) > self::RECORDING_PART_MAX_BYTES) {
            return $this->json->json(413, ['error' => 'This part is empty or too large.']);
        }

        $this->session->close();
        $result = $this->recordings->appendPart($attempt, $call, $part, $bytes, $this->recordingMaxBytes, $this->clock->now());
        $code = $result['ok'] ? 200 : match ($result['reason']) {
            'gap' => 409,
            'too_large' => 413,
            'finished' => 410,
            default => 503,
        };

        return $this->json->json($code, $result);
    }

    /**
     * POST /agent/ai-training/session/{attemptId}/recording/finish (call, complete, seconds) — the recorded call is
     * over: the file is checked and made available (or partial / failed). Safe to repeat.
     */
    public function recordingFinish(ServerRequestInterface $request): ResponseInterface
    {
        $attempt = $this->owned();
        $form = FormData::fromRequest($request);
        $call = (int) $form->string('call');

        if ($attempt === null || !$this->surface()->agentScope || !$attempt->recordingSelected || $call < 1) {
            return $this->json->json(404, ['error' => 'This call is not recorded.']);
        }

        $this->session->close();
        $seconds = (int) $form->string('seconds');
        $status = $this->recordings->finish($attempt, $call, $form->string('complete') === '1', $seconds > 0 ? min($seconds, $this->maxCallSeconds + 60) : null, $this->clock->now());

        return $status === null
            ? $this->json->json(404, ['error' => 'This call has no recording.'])
            : $this->json->json(200, ['status' => $status]);
    }

    /**
     * POST …/heartbeat — the live call is still running (every few seconds from the trainee's browser),
     * with the conversation so far. 409 when this call is no longer the live one.
     */
    public function heartbeat(ServerRequestInterface $request): ResponseInterface
    {
        $attempt = $this->owned(mustBeOpen: true);

        if ($attempt === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $form = FormData::fromRequest($request);
        $call = (int) $form->string('call');
        $lines = DbTrainingAttemptRepository::transcriptLines(json_decode($form->string('transcript'), true));

        if (!$this->attempts->heartbeat($attempt->id, $call, $lines, $this->clock->now())) {
            return $this->json->json(409, ['error' => 'This call is no longer the live call of this training.']);
        }

        return $this->json->json(200, ['ok' => true]);
    }

    /** POST …/tool — the AI customer's two tools, answered here so the rules are the application's. */
    public function tool(ServerRequestInterface $request): ResponseInterface
    {
        $attempt = $this->owned(mustBeOpen: true);

        if ($attempt === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $name = FormData::fromRequest($request)->string('name');
        $items = (array) ($attempt->scenario['items'] ?? []);
        $total = count($items);

        if ($name === RealtimeConnector::TOOL_NEXT_ITEM) {
            $next = $this->attempts->takeNextItem($attempt->id, $total, $this->clock->now());

            if ($next === null) {
                return $this->json->json(200, ['output' => [
                    'nothing_left' => true,
                    'say' => 'You have asked for every item. If there is a detail of an item you have not mentioned yet, mention it briefly now; otherwise, when asked if you want anything else, say that is all.',
                ]]);
            }

            return $this->json->json(200, ['output' => self::itemForCustomer($items[$next['index']], $total - $next['index'] - 1)]);
        }

        if ($name === ReadBackCheck::TOOL && $attempt->aiProvider === GeminiLiveConnector::ID && (int) ($attempt->scenario['version'] ?? 1) >= 2) {
            // Gemini's customer asks this application to compare the employee's read-back with its order (food only);
            // the answer goes back to the customer, never into the trainee's order or the score.
            $raw = FormData::fromRequest($request)->string('args');
            $args = strlen($raw) <= 20000 ? json_decode($raw, true) : null;

            return $this->json->json(200, ['output' => ReadBackCheck::compare($items, is_array($args) ? $args : [])]);
        }

        if ($name === RealtimeConnector::TOOL_END_CALL && (int) ($attempt->scenario['version'] ?? 1) >= 2) {
            // Version 2 (owner, 2026-12-10): the call ends like a real one. The AI customer may hang up at once when
            // the Practice Order is in, or when the employee has wrapped up (their latest words) and the customer has
            // said every item of its order — no Practice Order is needed for the CALL to end; the training simply
            // waits for it. Anything else — an early "Bye, thank you" before ordering (a real call ended that way), or
            // the customer leaving while the employee is still busy — gets ONE check: the customer is asked to look
            // again (end_call_refused.md, its own provider's words), and its next request before the employee speaks
            // again (`checked`) is final: an employee who insists is never kept on the line. The employee's own
            // controls (Hang up, Finish Training, Cancel) and the silence and time limits are not involved.
            $form = FormData::fromRequest($request);
            $raw = $form->string('said');
            $said = strlen($raw) <= 60000 ? json_decode($raw, true) : null;
            $customerLines = is_array($said) ? array_values(array_filter($said, 'is_string')) : [];

            if ($form->string('checked') === '1'
                || $this->submittedPracticeOrders($attempt) !== []
                || EndCallContext::concluded($items, $customerLines, $form->string('heard'))) {
                return $this->json->json(200, ['allow' => true, 'output' => ['ok' => true]]);
            }

            $provider = $attempt->aiProvider === GeminiLiveConnector::ID ? CustomerPrompt::GEMINI : CustomerPrompt::OPENAI;

            return $this->json->json(200, ['allow' => false, 'output' => [
                'ok' => false,
                'call_continues' => true,
                'message' => $this->prompts->endCallRefused($provider),
            ]]);
        }

        if ($name === RealtimeConnector::TOOL_END_CALL) {
            $reason = FormData::fromRequest($request)->string('reason');
            $given = (int) ($attempt->state['next'] ?? 0);

            // The model's wish to hang up is checked against what this application knows was said.
            if ($reason !== 'employee_asked' && $given < $total) {
                return $this->json->json(200, ['allow' => false, 'output' => [
                    'ok' => false,
                    'message' => 'Do not hang up yet: you still have more food to order. Continue the call and use next_order_item when asked for anything else.',
                ]]);
            }

            return $this->json->json(200, ['allow' => true, 'output' => ['ok' => true]]);
        }

        return $this->json->json(422, ['error' => 'Unknown tool.']);
    }

    /**
     * One item as the customer is told it: the item and how many first, its details kept for when the
     * employee asks. An attempt started before items carried details still gets its one-line item.
     *
     * @return array<string, mixed>
     */
    private static function itemForCustomer(mixed $item, int $left): array
    {
        if (!is_array($item)) {
            return ['item' => (string) $item, 'items_left_after_this' => $left];
        }

        $details = array_values(array_filter((array) ($item['details'] ?? []), 'is_string'));

        return [
            'item' => (string) ($item['name'] ?? ''),
            'quantity' => $item['qty'] ?? 1,
            'details' => $details,
            'items_left_after_this' => $left,
            'how_to_order_it' => $details === []
                ? 'Ask for this item the way a person would (how many, if more than one). It has no other choices.'
                : 'Ask for just this item now, the way a person would: the item, and how many if more than one. Keep the details for when the employee asks about them, and answer only what they ask. If they never ask about a detail, mention it briefly before you say that is all.',
        ];
    }

    /** POST …/call-done — the call ended: its length, how it ended, and the conversation. */
    public function callDone(ServerRequestInterface $request): ResponseInterface
    {
        $attempt = $this->owned();

        if ($attempt === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $form = FormData::fromRequest($request);
        $callText = $form->string('call');
        // The provider and model come from the attempt (what this call actually used), never from the browser.
        $provider = $this->providers->forAttempt($attempt);
        $metricsText = $form->string('metrics');
        $this->attempts->recordCallEnd(
            $attempt->id,
            ctype_digit($callText) ? (int) $callText : null,
            min($this->maxCallSeconds + 60, max(0, (int) $form->string('seconds'))),
            DbTrainingAttemptRepository::transcriptLines(json_decode($form->string('transcript'), true)),
            $form->string('reason'),
            $this->clock->now(),
            $metricsText === '' ? null : CallMetrics::sanitize(json_decode($metricsText, true), $attempt->aiProvider, $attempt->aiModel ?? $provider?->model()),
        );

        return $this->json->json(200, ['ok' => true]);
    }

    /** POST …/practice — open Practice Order for THIS attempt (the existing safe link and attempt row). */
    public function practice(): ResponseInterface
    {
        $surface = $this->surface();
        $attempt = $this->owned(mustBeOpen: true);
        $order = $attempt === null ? null : $this->orders->find($attempt->source, $attempt->accountId, $attempt->sourceOrderId, $surface->agentScope);

        if ($attempt === null || $order === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $link = PracticeReadiness::of($order);

        if (!$link->isReady() || $link->url === null) {
            return $this->json->json(422, ['error' => 'Not ready for a Practice Order: ' . $link->reason . '.']);
        }

        // The existing attempt service: opening the link twice resumes the same practice attempt.
        $outcome = $this->practiceAttempts->start(
            $attempt->accountId,
            $attempt->sourceOrderId,
            $this->testActor->initiatorType(),
            $this->testActor->initiatorId(),
        );

        if (!$outcome->isAllowed() || $outcome->attempt === null) {
            return $this->json->json(409, ['error' => (string) $outcome->refusal]);
        }

        $this->attempts->update($attempt->id, ['practice_attempt_id' => $outcome->attempt->id], $this->clock->now());

        return $this->json->json(200, ['url' => $link->url]);
    }

    /** POST …/finish — import demo orders, find the one THIS attempt produced, score it. */
    public function finish(): ResponseInterface
    {
        $attempt = $this->owned();
        $surface = $this->surface();

        if ($attempt === null || $attempt->status === 'CANCELLED') {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        // Already scored (an automatic re-check and a click, or two tabs): answer with the result, never
        // a second evaluation.
        if ($attempt->status === 'COMPLETED') {
            return $this->json->json(200, ['status' => 'COMPLETED', 'score' => $attempt->score, 'url' => $this->urlGenerator->generate($surface->resultRoute, ['attemptId' => $attempt->publicId])]);
        }

        $now = $this->clock->now();

        // A live call is NOT ended here: a manual Finish hangs up in the browser first (and records the call);
        // the automatic check must never cut a running conversation — when the order matches, the customer says
        // goodbye and the browser hangs up; when it does not, the call simply goes on.

        if ($attempt->practiceAttemptId === null) {
            return $this->json->json(200, ['status' => 'OPEN', 'message' => 'Open Practice Order, enter the customer\'s order and submit it — then press Finish Training.']);
        }

        $this->session->close();
        $import = null;

        try {
            // The existing Demo Order import: it reads the submitted Practice Orders that have arrived and
            // links each to the practice attempt whose window covers it.
            $import = $this->demoSync->sync();
        } catch (Throwable $e) {
            $this->logger->warning('Demo order import during training finish failed.', ['reason' => 'ai_training_demo_import_failed', 'error_class' => $e::class]);
        }

        $found = $this->matcher->find($attempt, $import, $now);
        $row = $found['row'];

        if ($row === null) {
            $this->logger->info('AI training finish: no Practice Order yet.', ['reason' => 'ai_training_awaiting_' . $found['reason'], 'attempt' => $attempt->publicId]);
            $this->attempts->update($attempt->id, ['status' => 'AWAITING', 'failure_reason' => mb_substr($found['message'], 0, 255)], $now);

            return $this->json->json(200, ['status' => 'AWAITING', 'reason' => $found['reason'], 'message' => $found['message']]);
        }

        try {
            $demo = DbDemoOrderRepository::fromRow($row);
            // The policy that applies to the submitted order — the same one Manage Orders and Practice
            // Orders use for it — and a result that saves its version and breakdown.
            $policy = $this->scorer->policyFor($attempt, $demo);
            $scored = $this->scorer->score($this->scorer->comparison($attempt, $demo, $policy), $policy);
        } catch (Throwable $e) {
            // Evaluation failed: nothing is saved, the attempt stays open, and Finish can simply be pressed again.
            $this->logger->error('AI training evaluation failed.', ['reason' => 'ai_training_evaluation_failed', 'error_class' => $e::class, 'attempt' => $attempt->publicId]);

            return $this->json->json(500, ['status' => 'OPEN', 'error' => 'The result could not be calculated. Press Finish Training again in a moment.']);
        }

        // Conditional on the attempt still being open: of two simultaneous requests, one saves the result
        // and the other simply answers with it.
        $this->attempts->complete($attempt->id, [
            'demo_order_id' => (int) $row['id'],
            'score' => $scored['score'],
            'result_json' => TrainingScorer::breakdown($scored),
            'failure_reason' => null,
            'finished_at' => DbDateTime::format($now),
        ], $now);

        // Whichever request saved the result, answer with the saved score (one evaluation only).
        $saved = $this->attempts->find($attempt->publicId);

        return $this->json->json(200, [
            'status' => 'COMPLETED',
            'score' => $saved?->score,
            'url' => $this->urlGenerator->generate($surface->resultRoute, ['attemptId' => $attempt->publicId]),
        ]);
    }

    /** POST …/cancel */
    public function cancel(): ResponseInterface
    {
        $attempt = $this->owned(mustBeOpen: true);

        if ($attempt === null) {
            return $this->json->json(404, ['error' => 'This training session is not available.']);
        }

        $now = $this->clock->now();
        // Keeps a live call's saved conversation (history), then cancels.
        $this->attempts->endCallFor($attempt->id, 'cancelled', $now, ['status' => 'CANCELLED', 'finished_at' => DbDateTime::format($now)]);

        return $this->json->json(200, ['url' => $this->urlGenerator->generate($this->surface()->indexRoute)]);
    }

    /** The attempt named in the URL, when it belongs to the signed-in person (and their store scope). */
    private function owned(bool $mustBeOpen = false): ?TrainingAttempt
    {
        $id = (string) $this->currentRoute->getArgument('attemptId');
        $attempt = $id === '' ? null : $this->attempts->find($id);

        // Own = the same person. For agents and trainees that is the same Order58 account in either role
        // (see AttemptOwnership); the attempt's stored type is left as it was.
        if ($attempt === null
            || !AttemptOwnership::owns($this->testActor->initiatorType(), $this->testActor->initiatorId(), $attempt->actorType, $attempt->actorId)
            || ($this->surface()->agentScope && !$this->scope->admitsStore($attempt->accountId))
            || ($mustBeOpen && !$attempt->isOpen())) {
            return null;
        }

        return $attempt;
    }

    private function surface(): TrainingSurface
    {
        return str_starts_with((string) $this->currentRoute->getName(), 'agent.') ? TrainingSurface::agent() : TrainingSurface::staff();
    }

    private function notFound(): ResponseInterface
    {
        return $this->viewRenderer
            ->withLayout($this->surface()->layout)
            ->render(__DIR__ . '/missing', ['surface' => $this->surface()])
            ->withStatus(404);
    }
}
