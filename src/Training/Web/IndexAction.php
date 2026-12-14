<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Order58\Web\CaseOrders\CaseOrderSyncControl;
use App\Shared\Application\Time\AppTimeZone;
use App\Shared\Domain\Clock\ClockInterface;
use App\Training\Application\AttemptOwnership;
use App\Training\Application\PracticeReadiness;
use App\Training\Application\SyncSettings;
use App\Training\Application\Voice\VoiceProviders;
use App\Shared\Web\Actor\PracticeStoreScope;
use App\Training\Domain\OrderAttemptsFilter;
use App\Training\Domain\SyncJobRepositoryInterface;
use App\Training\Domain\TrainingOrderQuery;
use App\Training\Domain\TrainingOrderReaderInterface;
use App\Training\Domain\TrainingProgress;
use App\Training\Domain\TrainingProgressFilter;
use App\Training\Domain\TrainingStoreReaderInterface;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use App\Training\Infrastructure\DbTrainingPreferenceRepository;
use App\OrderTesting\Domain\InitiatorType;
use App\OrderTesting\Domain\TestActorInterface;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function array_merge;
use function array_sum;
use function ceil;
use function max;

/**
 * AI Order Training (GET /ai-training, and /agent/ai-training for agents).
 *
 * Reads the local tables only: no Order58 request is made to draw the page. One query for the page of
 * orders, one for its count, one for the page's store names, one for the store list — never a query per
 * row, and never an order's full record or items.
 */
readonly class IndexAction
{
    public function __construct(
        private WebViewRenderer $viewRenderer,
        private TrainingOrderReaderInterface $orders,
        private TrainingStoreReaderInterface $stores,
        private SyncJobRepositoryInterface $jobs,
        private CaseOrderSyncControl $caseOrderSync,
        private UrlGeneratorInterface $urlGenerator,
        private AppTimeZone $timeZone,
        private ClockInterface $clock,
        private SyncSettings $settings,
        private DbTrainingAttemptRepository $attempts,
        private TestActorInterface $testActor,
        private VoiceProviders $providers,
        private DbTrainingPreferenceRepository $preferences,
        private int $callStaleSeconds = 120,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $surface = $this->surface();
        $params = $request->getQueryParams();
        $query = TrainingOrderQuery::fromRequest($params, $this->timeZone->zone());
        $ownPanel = TrainingPanel::applies($surface, $this->testActor);
        // An administrator on the staff list: the compact layout, the Attempts filter and the reports button. Operation
        // users share the address and keep the list as it was.
        $admin = !$surface->agentScope && $this->testActor->initiatorType() === InitiatorType::Admin;
        $panel = [];

        if ($ownPanel) {
            // The Agent and Trainee Panels' quick status filters: how many orders each covers under the other filters, and the
            // chosen one. Read-only, and always about the signed-in person ({@see TrainingProgress}).
            $types = AttemptOwnership::typesFor($this->testActor->initiatorType());
            $actorId = $this->testActor->initiatorId();
            $progress = TrainingProgress::fromRequest($params['training'] ?? null);
            $counts = $this->orders->progressCounts($query, $surface->agentScope, $types, $actorId);
            $total = $progress === null ? array_sum($counts) : $counts[$progress->value];
            $query = $query->withProgress($progress === null ? null : new TrainingProgressFilter($progress, $types, $actorId));
            $panel = [
                'progressCounts' => $counts,
                'summary' => $this->attempts->summaryFor($types, $actorId, PracticeStoreScope::storeSql('s', 'source_id')),
            ];
        } else {
            if ($admin) {
                $query = $query->withAttempts(OrderAttemptsFilter::fromRequest($params['attempts'] ?? null));
            }

            $total = $this->orders->count($query, $surface->agentScope);
        }

        $pageCount = max(1, (int) ceil($total / $query->perPage));

        if ($query->page > $pageCount) {
            $query = $query->withPage($pageCount);
        }

        $rows = [];
        $page = $this->orders->page($query, $surface->agentScope);
        $keys = [];

        foreach ($page as $order) {
            $keys[] = [$order->source->value, $order->accountId, $order->sourceOrderId];
        }

        // One query for the whole page; an agent counts only their own attempts.
        $attemptCounts = $this->attempts->countsFor(
            $keys,
            $surface->agentScope ? AttemptOwnership::typesFor($this->testActor->initiatorType()) : null,
            $surface->agentScope ? $this->testActor->initiatorId() : null,
        );

        // The reader's OWN training state per order (staff train too): Start / Resume / Start New Training.
        $trainingStates = $this->attempts->trainingStatesFor($keys, AttemptOwnership::typesFor($this->testActor->initiatorType()), $this->testActor->initiatorId(), $this->clock->now(), $this->callStaleSeconds);

        // The agent mount's Score and Call Time columns: the reader's own latest scored attempt per order — one
        // attempt for both figures — in one query.
        $latestResults = $surface->agentScope
            ? $this->attempts->latestResultsFor($keys, AttemptOwnership::typesFor($this->testActor->initiatorType()), $this->testActor->initiatorId())
            : [];

        foreach ($page as $order) {
            $rows[] = [
                'order' => $order,
                'link' => PracticeReadiness::of($order),
                'date' => $this->formatDate($order->createdAt, $order->timezone),
            ];
        }

        $data = [
            'surface' => $surface,
            'query' => $query,
            'rows' => $rows,
            'total' => $total,
            'pageCount' => $pageCount,
            'stores' => $this->stores->all($surface->agentScope),
            'maxDates' => $this->settings->maxDates,
            'today' => $this->clock->now()->setTimezone($this->timeZone->zone())->format('Y-m-d'),
            'activeJobs' => $surface->canSync ? $this->activeJobs() : [],
            'attemptCounts' => $attemptCounts,
            'trainingStates' => $trainingStates,
            'latestResults' => $latestResults,
            'aiProviders' => $this->providerChoice(),
            // AI Training Reports are administrators-only (their routes are in the administrator group), so the button
            // is offered to administrators and to nobody else.
            'canViewReports' => $surface->canSync && $admin,
            'admin' => $admin,
        ] + $panel;

        if ($surface->canSync) {
            // The existing Case Order control, pointed at this module's own two routes — the same
            // SyncAction and StatusAction classes, mounted where operation users may reach them.
            $data = array_merge($data, $this->caseOrderSync->viewParameters($params), [
                'caseOrderSyncUrl' => $this->urlGenerator->generate('ai-training.case-orders.sync'),
                'caseOrderStatusUrl' => $this->urlGenerator->generate('ai-training.case-orders.status'),
            ]);
        }

        return $this->viewRenderer
            ->withLayout($surface->layout)
            ->render(__DIR__ . ($ownPanel ? '/panel/index' : '/index'), $data);
    }

    protected function surface(): TrainingSurface
    {
        return TrainingSurface::staff();
    }

    /**
     * Setting AI Tool: the reader's own provider for new trainings, and every provider with its configured model.
     * Names only — no key, no configuration value beyond the model and voice names.
     *
     * @return array{current: string, providers: list<array{id: string, label: string, model: string, configured: bool, problem: ?string}>}
     */
    private function providerChoice(): array
    {
        $current = $this->providers->preferred($this->preferences->providerFor($this->testActor->initiatorType()->value, $this->testActor->initiatorId()));
        $list = [];

        foreach ($this->providers->all() as $provider) {
            $list[] = ['id' => $provider->id(), 'label' => $provider->label(), 'model' => $provider->model(), 'configured' => $provider->isConfigured(), 'problem' => $provider->problem()];
        }

        return ['current' => $current->id(), 'providers' => $list];
    }

    /**
     * Syncs running now, so the dialog can show one again after a reload instead of starting a second.
     *
     * @return list<array{id: int, store: int}>
     */
    private function activeJobs(): array
    {
        $jobs = [];

        foreach ($this->jobs->active($this->clock->now()) as $job) {
            $jobs[] = ['id' => $job->id, 'store' => $job->accountId];
        }

        return $jobs;
    }

    /**
     * Month and day, in the order's own timezone when it carries a valid one — that is when the customer
     * ordered. Null when the order has no date.
     */
    private function formatDate(?int $createdAt, ?string $timezone): ?string
    {
        if ($createdAt === null) {
            return null;
        }

        $zone = $this->timeZone->zone();

        if ($timezone !== null && $timezone !== '') {
            try {
                $zone = new DateTimeZone($timezone);
            } catch (Throwable) {
                // An unknown zone name falls back to the application's own.
            }
        }

        return (new DateTimeImmutable('@' . $createdAt))->setTimezone($zone)->format('M j');
    }
}
