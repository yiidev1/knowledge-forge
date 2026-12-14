<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\OrderTesting\Application\Comparison\ReceiptComparison;
use App\OrderTesting\Domain\Comparison\OrderComparison;
use App\OrderTesting\Domain\DemoOrder;
use App\OrderTesting\Domain\InitiatorType;
use App\OrderTesting\Domain\TestActorInterface;
use App\OrderTesting\Infrastructure\DbDemoOrderRepository;
use App\Shared\Web\Actor\PracticeStoreScope;
use App\Training\Application\AttemptOwnership;
use App\Training\Application\Session\TrainingScorer;
use App\Training\Domain\CallRecording;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingOrderReaderInterface;
use App\Training\Infrastructure\DbCallRecordingRepository;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use App\Shared\Domain\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function array_keys;
use function ceil;
use function ctype_digit;
use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function max;
use function parse_str;
use function preg_match;
use function str_starts_with;
use function trim;

/**
 * Training results: every attempt on one order, and one attempt's receipt comparison.
 *
 * Administrators and operation users see every attempt; an agent or trainee sees only their own (the same
 * Order58 account, in either role — see AttemptOwnership) — enforced in the
 * query and again on the single-attempt page, never by hiding links. The expected receipt is shown only
 * for a COMPLETED attempt, so an attempt in progress cannot be used to read the answer.
 */
final readonly class ResultsController
{
    /**
     * Whether the result page prints each section's own percentage (the badges beside Customer details, Order details,
     * Delivery address and Order items). Hidden for now (owner request, 2026-12-10) — presentation only: the sections
     * are scored as always and the overall match score is the same figure. True shows them again.
     */
    public const SHOW_SECTION_SCORES = false;

    public function __construct(
        private WebViewRenderer $viewRenderer,
        private CurrentRoute $currentRoute,
        private TestActorInterface $testActor,
        private PracticeStoreScope $scope,
        private TrainingOrderReaderInterface $orders,
        private DbTrainingAttemptRepository $attempts,
        private TrainingScorer $scorer,
        private ConnectionInterface $connection,
        private DbCallRecordingRepository $recordings,
        private UrlGeneratorInterface $urlGenerator,
        private ClockInterface $clock,
        private int $callStaleSeconds = 120,
    ) {}

    /** GET …/order/{source}/{sourceId}/{orderId}/results */
    public function list(): ResponseInterface
    {
        $surface = $this->surface();
        $source = OrderSource::ofOrder((string) $this->currentRoute->getArgument('source'));
        $accountId = (int) $this->currentRoute->getArgument('sourceId');
        $orderId = (int) $this->currentRoute->getArgument('orderId');
        $order = $source === null ? null : $this->orders->find($source, $accountId, $orderId, $surface->agentScope);

        if ($order === null || $source === null) {
            return $this->render('missing', [], 404);
        }

        $mine = $surface->agentScope;
        $attempts = $this->attempts->forOrder(
            $source->value,
            $accountId,
            $orderId,
            $mine ? AttemptOwnership::typesFor($this->testActor->initiatorType()) : null,
            $mine ? $this->testActor->initiatorId() : null,
        );

        // Optional AI provider filter (known ids only; anything else shows every attempt).
        parse_str($this->currentRoute->getUri()?->getQuery() ?? '', $queryParams);
        $provider = is_string($queryParams['provider'] ?? null) && in_array($queryParams['provider'], ['openai', 'gemini'], true) ? $queryParams['provider'] : '';

        // A call whose browser went away is shown as disconnected (Awaiting order submission), not In progress.
        return $this->render('results', ['order' => $order, 'attempts' => $attempts, 'now' => new \DateTimeImmutable(), 'staleSeconds' => $this->callStaleSeconds, 'providerFilter' => $provider, 'demoTotals' => $this->demoTotals($attempts), 'recordingPlayers' => $this->recordingPlayers($attempts, $surface), 'admin' => !$surface->agentScope && $this->testActor->initiatorType() === InitiatorType::Admin]);
    }

    /**
     * The results list's Recording column — for a real administrator on the staff pages only (never an agent, a
     * trainee, an operation user, or an administrator acting as a user, who is on the agent pages): per attempt its
     * playable recorded calls (partial ones too), for the play button's popup, with the same protected address the
     * result page's player uses. One query, and only when an attempt on the list was recorded. Null: no column.
     *
     * @param array<array-key, mixed> $attempts the listed attempts
     * @return array<string, list<array{call: int, status: string, seconds: ?int, startedAt: \DateTimeImmutable, url: string}>>|null
     */
    private function recordingPlayers(array $attempts, TrainingSurface $surface): ?array
    {
        if ($surface->agentScope || $this->testActor->initiatorType() !== InitiatorType::Admin) {
            return null;
        }

        $recorded = [];
        foreach ($attempts as $attempt) {
            if ($attempt instanceof TrainingAttempt && $attempt->recordingSelected) {
                $recorded[$attempt->id] = $attempt->publicId;
            }
        }

        $now = $this->clock->now();
        $out = [];

        foreach ($this->recordings->forAttempts(array_keys($recorded)) as $attemptId => $calls) {
            foreach ($calls as $recording) {
                if (isset($recorded[$attemptId]) && $recording->playable($now, CallRecording::STALE_SECONDS)) {
                    $out[$recorded[$attemptId]][] = [
                        'call' => $recording->call,
                        'status' => $recording->effectiveStatus($now, CallRecording::STALE_SECONDS),
                        'seconds' => $recording->durationSeconds,
                        'startedAt' => $recording->startedAt,
                        'url' => $this->urlGenerator->generate('training-reports.recording', ['recordingId' => $recording->publicId]),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * GET …/attempt/{attemptId}/result — the attempt's order comparison, laid out as Manage Orders lays out a
     * demo order beside its original, from the comparison and score this module already computes.
     */
    public function detail(): ResponseInterface
    {
        $attempt = $this->visible();

        if ($attempt === null) {
            return $this->render('missing', [], 404);
        }

        return $this->resultPage($attempt);
    }

    /**
     * GET /agent/ai-training/last-result — "Last Order Result": the signed-in person's OWN most recently completed
     * and evaluated training (newest completion first, the higher id when two finished in the same second), shown
     * with the result page itself — the same comparison, the same score. Only their own attempts are ever looked
     * at (the effective identity, so an administrator acting as a user sees that user's result), on a store still
     * in their practice scope. None yet: a short empty state that leads back to AI Order Training.
     */
    public function last(): ResponseInterface
    {
        $attempt = $this->attempts->latestCompletedFor(
            AttemptOwnership::typesFor($this->testActor->initiatorType()),
            $this->testActor->initiatorId(),
            fn(int $accountId): bool => !$this->surface()->agentScope || $this->scope->admitsStore($accountId),
        );

        if ($attempt === null) {
            return $this->render('last-empty', []);
        }

        return $this->resultPage($attempt);
    }

    /**
     * GET /agent/ai-training/testing-results — "Testing Results": the signed-in person's OWN completed training
     * results, grouped by order (newest practice first; a page is 25 order groups, so an order's attempts stay
     * together), each attempt on its own row with its score, call time and practice time, and the Average Call Time
     * of all of them. Only their own attempts (the effective identity, as Last Order Result) on stores still in
     * their practice scope — in the query itself. View Details opens the attempt's existing result page in a
     * dialog ({@see detail()} with `?embed=1`), which applies the same ownership rule again.
     */
    public function testing(): ResponseInterface
    {
        $types = AttemptOwnership::typesFor($this->testActor->initiatorType());
        $actorId = $this->testActor->initiatorId();
        $scope = PracticeStoreScope::storeSql('s', 'source_id');
        parse_str($this->currentRoute->getUri()?->getQuery() ?? '', $queryParams);
        $pageParam = $queryParams['page'] ?? null;
        $page = is_string($pageParam) && ctype_digit($pageParam) ? max(1, (int) $pageParam) : 1;
        $perPage = 25;
        // The list can be narrowed to one order number.
        $orderParam = $queryParams['order'] ?? null;
        $order = is_string($orderParam) && preg_match('/\A[1-9]\d{0,17}\z/', trim($orderParam)) === 1 ? (int) trim($orderParam) : null;
        $results = $this->attempts->testingResults($types, $actorId, $scope, $page, $perPage, $order);

        return $this->render('panel/testing-results', [
            'groups' => $results['groups'],
            'total' => $results['total'],
            'page' => $page,
            'pageCount' => max(1, (int) ceil($results['total'] / $perPage)),
            'average' => $this->attempts->averageCallTime($types, $actorId, $scope),
            'title' => TrainingPanel::resultsTitle($this->testActor),
            'orderFilter' => $order,
            'summary' => $this->attempts->summaryFor($types, $actorId, $scope),
        ]);
    }

    /** The result page for one attempt the reader may see. */
    private function resultPage(TrainingAttempt $attempt): ResponseInterface
    {
        [$demo, $comparison] = $this->compared($attempt);
        // The result as it was scored: the policy its saved result names (v1 when it names none).
        $policy = $demo === null ? null : $this->scorer->policyFor($attempt, $demo);

        return $this->render('result', [
            'showSectionScores' => self::SHOW_SECTION_SCORES,
            'attempt' => $attempt,
            'storeName' => $this->storeName($attempt),
            'demo' => $demo,
            'comparison' => $comparison,
            'score' => $comparison === null ? null : $this->scorer->score($comparison, $policy),
            'recordings' => $this->recordingsFor($attempt),
            // The Agent and Trainee Panels' plain-words list of what differed, above the same comparison. Null elsewhere, and
            // when the items could not be compared: nothing found would then read as "everything matches".
            'findings' => $comparison === null || !$this->ownPanel() || !$comparison->itemsWereCompared() ? null : ResultFindings::from($comparison, $policy?->isUnified() ?? false),
            'ownPanel' => $this->ownPanel(),
        ]);
    }

    /**
     * The attempt's recorded calls, for an administrator only (agents and trainees never see or hear recordings, and
     * neither does an administrator acting as a user): each call's status and, when it can be played, the protected
     * address of its audio (an administrator-only report route).
     *
     * @return list<array{call: int, status: string, seconds: ?int, startedAt: \DateTimeImmutable, url: ?string}>
     */
    private function recordingsFor(TrainingAttempt $attempt): array
    {
        if (!$attempt->recordingSelected || $this->testActor->initiatorType() !== InitiatorType::Admin) {
            return [];
        }

        $now = $this->clock->now();
        $out = [];

        foreach ($this->recordings->forAttempt($attempt->id) as $recording) {
            // One its page never closed is closed now (made seekable; partial or failed) — see closeIfStale().
            $recording = $this->recordings->closeIfStale($recording, $now);
            $out[] = [
                'call' => $recording->call,
                'status' => $recording->effectiveStatus($now, CallRecording::STALE_SECONDS),
                'seconds' => $recording->durationSeconds,
                'startedAt' => $recording->startedAt,
                'url' => $recording->playable($now, CallRecording::STALE_SECONDS)
                    ? $this->urlGenerator->generate('training-reports.recording', ['recordingId' => $recording->publicId])
                    : null,
            ];
        }

        return $out;
    }

    /**
     * GET …/attempt/{attemptId}/receipt — the same attempt as two receipts side by side, inside this module.
     *
     * Exactly the access rule of the comparison page ({@see visible()}): an agent or trainee reaches only their
     * own attempts on a store in scope; everybody else is answered as an attempt that does not exist. An
     * attempt not completed yet has no receipt, and says so.
     */
    public function receipt(): ResponseInterface
    {
        $attempt = $this->visible();

        if ($attempt === null) {
            return $this->render('missing', [], 404);
        }

        [$demo, $comparison] = $this->compared($attempt);

        return $this->render('receipt', [
            'attempt' => $attempt,
            'storeName' => $this->storeName($attempt),
            'demo' => $demo,
            'receipt' => $comparison === null ? null : ReceiptComparison::from($comparison),
        ]);
    }

    /**
     * The attempt's matched Practice Order and its comparison with the attempt's expected order — the same
     * comparison and the same scorer as always; nothing here re-scores or re-attributes anything.
     *
     * @return array{0: ?DemoOrder, 1: ?OrderComparison}
     */
    private function compared(TrainingAttempt $attempt): array
    {
        if ($attempt->status !== 'COMPLETED' || $attempt->demoOrderId === null) {
            return [null, null];
        }

        $row = (new Query($this->connection))->from('{{%order_testing_demo_orders}}')->where(['id' => $attempt->demoOrderId])->one();

        if (!is_array($row)) {
            return [null, null];
        }

        $demo = DbDemoOrderRepository::fromRow($row);

        return [$demo, $this->scorer->comparison($attempt, $demo, $this->scorer->policyFor($attempt, $demo))];
    }

    /**
     * The matched Practice Orders' final totals (`total_amount`, as stored), by id — one query for the whole list.
     *
     * @param array<array-key, mixed> $attempts
     *
     * @return array<int, ?string>
     */
    private function demoTotals(array $attempts): array
    {
        $ids = [];
        foreach ($attempts as $attempt) {
            if ($attempt instanceof TrainingAttempt && $attempt->demoOrderId !== null) {
                $ids[] = $attempt->demoOrderId;
            }
        }

        if ($ids === []) {
            return [];
        }

        $totals = [];
        foreach ((new Query($this->connection))->select(['id', 'total_amount'])->from('{{%order_testing_demo_orders}}')->where(['id' => $ids])->all() as $row) {
            if (is_array($row)) {
                $totals[(int) $row['id']] = is_numeric($row['total_amount'] ?? null) ? (string) $row['total_amount'] : null;
            }
        }

        return $totals;
    }

    private function storeName(TrainingAttempt $attempt): string
    {
        return $this->orders->find($attempt->source, $attempt->accountId, $attempt->sourceOrderId, false)?->storeName
            ?? ('Store #' . $attempt->accountId);
    }

    private function visible(): ?TrainingAttempt
    {
        $id = (string) $this->currentRoute->getArgument('attemptId');
        $attempt = $id === '' ? null : $this->attempts->find($id);

        if ($attempt === null) {
            return null;
        }

        if ($this->surface()->agentScope) {
            $own = AttemptOwnership::owns($this->testActor->initiatorType(), $this->testActor->initiatorId(), $attempt->actorType, $attempt->actorId);

            return $own && $this->scope->admitsStore($attempt->accountId) ? $attempt : null;
        }

        return $attempt;
    }

    /** `?embed=1`: the page shown inside the Testing Results dialog — the same page without the panel around it. */
    private function embedded(): bool
    {
        parse_str($this->currentRoute->getUri()?->getQuery() ?? '', $queryParams);

        return ($queryParams['embed'] ?? null) === '1';
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data, int $status = 200): ResponseInterface
    {
        $surface = $this->surface();

        // The Agent and Trainee Panels' own attempts list; every other reader keeps the staff template.
        if ($view === 'results' && $this->ownPanel()) {
            $view = 'panel/results';
        }

        return $this->viewRenderer
            ->withLayout($this->embedded() ? __DIR__ . '/embed-layout.php' : $surface->layout)
            ->render(__DIR__ . '/' . $view, $data + ['surface' => $surface])
            ->withStatus($status);
    }

    /** Read in the Agent or the Trainee Panel ({@see TrainingPanel}): the wording and layout, never the access. */
    private function ownPanel(): bool
    {
        return TrainingPanel::applies($this->surface(), $this->testActor);
    }

    private function surface(): TrainingSurface
    {
        return str_starts_with((string) $this->currentRoute->getName(), 'agent.') ? TrainingSurface::agent() : TrainingSurface::staff();
    }
}
