<?php

declare(strict_types=1);

use App\Order58\Web\CaseOrders\CaseOrderSyncAsset;
use App\Order58\Web\CaseOrders\CaseOrderSyncViews;
use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Domain\OrderSource;
use App\Training\Domain\OrderTypeLabel;
use App\Training\Domain\Readiness;
use App\Training\Domain\TrainingOrder;
use App\Training\Domain\TrainingOrderQuery;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingStore;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * AI Order Training: filters, the order table, and — for administrators and operation users — the three
 * synchronisation controls. Every value printed is encoded; the phone and the store host that decide
 * readiness are never printed.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var bool $canViewReports administrators only: the button to AI Training Reports
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var TrainingSurface $surface
 * @var TrainingOrderQuery $query
 * @var list<array{order: TrainingOrder, link: Readiness, date: string|null}> $rows month and day, null when the order has none
 * @var int $total
 * @var int $pageCount
 * @var list<TrainingStore> $stores
 * @var int $maxDates
 * @var string $today
 * @var list<array{id: int, store: int}> $activeJobs syncs running now, so the dialog can show one again
 * @var array<string, array{results: int, attempts: int}> $attemptCounts results (completed) and counted attempts per order, as the reader may see them
 * @var array<string, array{stage: ?string, results: int, last: ?string}> $trainingStates the reader's OWN training state per order
 * @var array<string, array{score: float, callSeconds: ?int, attemptId: string}> $latestResults the reader's own latest scored attempt per order — its score and that same attempt's call time (agent mount only)
 * @var string|null $caseOrderSyncUrl
 * @var string|null $caseOrderStatusUrl
 * @var mixed $caseOrderRun
 * @var string|null $caseOrderBlockedReason
 * @var bool|null $caseOrderConfirmOpen
 * @var array{current: string, providers: list<array{id: string, label: string, model: string, configured: bool, problem: ?string}>} $aiProviders
 */

$assetManager->register(TrainingAsset::class);

if ($surface->canSync) {
    $assetManager->register(CaseOrderSyncAsset::class);
}

$this->setTitle('AI Order Training');
$this->setParameter('breadcrumbs', [['label' => 'AI Order Training']]);

$csrfField = (string) $csrf->hiddenInput();
$indexUrl = $urlGenerator->generate($surface->indexRoute);
$pageUrl = static function (int $page) use ($indexUrl, $query): string {
    $params = $query->toParams() + ($page > 1 ? ['page' => $page] : []);

    return $indexUrl . '?' . http_build_query($params);
};
$here = $pageUrl($query->page);
$first = $total === 0 ? 0 : $query->offset() + 1;
$last = min($total, $query->offset() + $query->perPage);
// The Score column is the agent mount's only: there the list is the reader's own training.
$showScore = $surface->agentScope;
// An amount as the comparison pages print it (two decimals, rounded on the stored digits), in dollars; none: a dash.
$money = static function (?string $value): string {
    $shown = MoneyDisplay::amount($value);

    return $shown === null ? '—' : '$' . Html::encode($shown);
};
// Setting AI Tool: the reader's own AI voice provider for new trainings.
$currentProvider = $aiProviders['providers'][0];
foreach ($aiProviders['providers'] as $candidate) {
    if ($candidate['id'] === $aiProviders['current']) {
        $currentProvider = $candidate;
    }
}
?>
<div class="aot" data-aot>
<div class="page-header">
    <div>
        <h1 class="page-header__title">AI Order Training</h1>
        <p class="page-header__subtitle">
            Select an order to practice restaurant order-taking and manage training order data.
        </p>
        <p class="aot-provider-current" data-aot-provider-current="<?= Html::encodeAttribute($currentProvider['id']) ?>">
            AI provider: <strong><?= Html::encode($currentProvider['label']) ?></strong>
            <span class="aot-provider-current__model">· <?= Html::encode($currentProvider['model']) ?></span>
            <?php if (!$currentProvider['configured']): ?>
                <span class="aot-provider-current__warning">— not configured on this server</span>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header__actions">
    <?php if ($surface->canSync): ?>
            <button class="btn btn--primary" type="button" data-practice-dialog-open="aot-sync-dialog">
                Sync Order58 Original Orders
            </button>
            <?= $this->render(CaseOrderSyncViews::trigger(), [
                'caseOrderBlockedReason' => $caseOrderBlockedReason,
                'confirmUrl' => $here . (str_contains($here, '?') ? '&' : '?') . 'confirm-case-orders=1',
                'buttonClass' => 'btn btn--secondary',
            ]) ?>
            <form method="post" action="<?= Html::encodeAttribute($urlGenerator->generate('order-testing.sync-demo-orders')) ?>">
                <?= $csrfField ?>
                <input type="hidden" name="return" value="ai-training">
                <button class="btn btn--secondary" type="submit" data-busy-label="Syncing…">Sync Demo Orders</button>
            </form>
    <?php endif; ?>
        <button class="btn btn--secondary" type="button" data-practice-dialog-open="aot-provider-dialog" data-aot-provider-open>
            Setting AI Tool
        </button>
        <?php if ($canViewReports): ?>
            <a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate('training-reports.overview')) ?>" data-aot-reports>View Training Reports</a>
        <?php endif; ?>
    </div>
</div>

<form class="card aot-filters" method="get" action="<?= Html::encodeAttribute($indexUrl) ?>" data-aot-filters>
    <div class="field aot-filters__store">
        <label class="field__label" for="aot-filter-store">Store</label>
        <div class="practice-store" data-practice-store>
            <select class="field__control practice-store__native" id="aot-filter-store" name="store" data-practice-store-select>
                <option value="">All stores</option>
                <?php foreach ($stores as $store): ?>
                    <option value="<?= $store->accountId ?>"<?= $query->store === $store->accountId ? ' selected' : '' ?>>
                        <?= Html::encode($store->label()) ?>
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="field">
        <label class="field__label" for="aot-filter-source">Order source</label>
        <select class="field__control" id="aot-filter-source" name="source">
            <?php foreach ([OrderSource::Original, OrderSource::Case, OrderSource::All] as $source): ?>
                <option value="<?= $source->value ?>"<?= $query->source === $source ? ' selected' : '' ?>><?= Html::encode($source->label()) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label class="field__label" for="aot-filter-type">Order type</label>
        <select class="field__control" id="aot-filter-type" name="type">
            <option value="">All types</option>
            <?php foreach (OrderTypeLabel::filterOptions() as $value => $label): ?>
                <option value="<?= $value ?>"<?= $query->type === $value ? ' selected' : '' ?>><?= Html::encode($label) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label class="field__label" for="aot-filter-order">Order number</label>
        <input class="field__control" id="aot-filter-order" name="order" inputmode="numeric" pattern="[0-9]*"
               placeholder="e.g. 17161771" value="<?= Html::encodeAttribute($query->orderNumber === null ? '' : (string) $query->orderNumber) ?>">
    </div>
    <div class="field">
        <label class="field__label" for="aot-filter-from">Order date from</label>
        <input class="field__control" type="date" id="aot-filter-from" name="date_from" value="<?= Html::encodeAttribute((string) $query->dateFrom) ?>">
    </div>
    <div class="field">
        <label class="field__label" for="aot-filter-to">Order date to</label>
        <input class="field__control" type="date" id="aot-filter-to" name="date_to" value="<?= Html::encodeAttribute((string) $query->dateTo) ?>">
    </div>
    <div class="field">
        <label class="field__label" for="aot-filter-size">Per page</label>
        <select class="field__control" id="aot-filter-size" name="per_page">
            <?php foreach (TrainingOrderQuery::PAGE_SIZES as $size): ?>
                <option value="<?= $size ?>"<?= $query->perPage === $size ? ' selected' : '' ?>><?= $size ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="aot-filters__actions">
        <button class="btn btn--primary" type="submit">Apply filters</button>
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($indexUrl) ?>">Reset filters</a>
    </div>
</form>

<div class="card aot-list">
    <p class="aot-list__summary" role="status">
        <?php if ($total === 0): ?>
            No orders match these filters.
        <?php else: ?>
            Showing <?= $first ?>–<?= $last ?> of <?= number_format($total) ?> <?= Html::encode(strtolower($query->source->label())) ?>, newest first.
        <?php endif; ?>
    </p>
    <div class="table-wrap aot-table-wrap">
        <table class="table aot-table<?= $showScore ? ' aot-table--scored' : '' ?>">
            <colgroup>
                <col class="aot-col-order"><col class="aot-col-store"><col class="aot-col-type"><col class="aot-col-total"><col class="aot-col-train">
                <?php if ($showScore): ?><col class="aot-col-score"><col class="aot-col-time"><?php endif; ?>
                <col class="aot-col-results">
            </colgroup>
            <thead>
                <tr>
                    <th scope="col">Order</th>
                    <th scope="col">Store</th>
                    <th scope="col">Type</th>
                    <th scope="col" title="The original order's final total, as Order58 recorded it">Total Amount</th>
                    <th scope="col">Training</th>
                    <?php if ($showScore): ?>
                        <th scope="col">Score</th>
                        <th scope="col">Call Time</th>
                    <?php endif; ?>
                    <th scope="col">Results</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($rows === []): ?>
                    <tr>
                        <td colspan="<?= $showScore ? 8 : 6 ?>" class="aot-empty">
                            <?php if ($query->source === OrderSource::Original && $query->store === null && $query->orderNumber === null && $query->dateFrom === null && $query->dateTo === null && $query->type === null): ?>
                                No Original Orders have been synchronised yet.<?= $surface->canSync ? ' Use “Sync Order58 Original Orders” to fetch a store\'s orders.' : '' ?>
                            <?php else: ?>
                                No orders match these filters. Try another store, source or date range.
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($rows as $row): ?>
                    <?php
                    $order = $row['order'];
                    $link = $row['link'];
                    $ready = $link->isReady();
                    $orderArgs = [
                        'source' => $order->source->value,
                        'sourceId' => $order->accountId,
                        'orderId' => $order->sourceOrderId,
                    ];
                    $orderKey = $order->source->value . '|' . $order->accountId . '|' . $order->sourceOrderId;
                    ?>
                    <tr>
                        <td class="aot-strong" data-label="Order">
                            #<?= Html::encode((string) $order->sourceOrderId) ?>
                            <?php if ($row['date'] !== null): ?>
                                <span class="aot-order-date"><?= Html::encode($row['date']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td data-label="Store"><?= Html::encode($order->storeName !== '' ? $order->storeName : 'Store #' . $order->accountId) ?></td>
                        <td data-label="Type"><?= Html::encode(OrderTypeLabel::label($order->type)) ?></td>
                        <td class="aot-nowrap aot-amount" data-label="Total Amount" data-aot-total><?= $money($order->totalAmount) ?></td>
                        <td class="aot-train-cell" data-label="Training">
                            <?php
                            // The reader's own state on this order (wording only — the session is reused either way):
                            // a session whose call never connected still reads Start Training (no label); a started,
                            // unfinished one Continue Training (it also brings back a closed floating panel, same
                            // session, no new call); after a result Train Again. One short label: the open session's
                            // stage, otherwise the newest outcome (Completed / Cancelled).
                            $mine = $trainingStates[$orderKey] ?? ['stage' => null, 'results' => 0, 'last' => null];
                    $open = $mine['stage'] !== null && $mine['stage'] !== 'READY';
                    $chip = $mine['stage'] === 'READY' ? null : ($mine['stage'] ?? ($mine['last'] ?? null));
                    $trainLabel = $open ? 'Continue Training' : ($mine['stage'] === null && $mine['results'] > 0 ? 'Train Again' : 'Start Training');
                    ?>
                            <?php if ($ready): ?>
                                <form method="post" action="<?= Html::encodeAttribute($urlGenerator->generate($surface->trainRoute, $orderArgs)) ?>" data-aot-train>
                                    <?= $csrfField ?>
                                    <button class="btn btn--primary btn--sm" type="submit" data-aot-train-label><?= Html::encode($trainLabel) ?></button>
                                </form>
                                <?php if ($chip !== null): ?>
                                    <span class="aot-stage aot-stage--<?= Html::encodeAttribute(strtolower($chip)) ?>" data-aot-stage><?= Html::encode(TrainingAttempt::listLabel($chip)) ?></span>
                                <?php endif; ?>
                            <?php else: ?>
                                <?php // Not ready (no phone, no store link…): no training can start; the reason is one hover away.?>
                                <span class="btn btn--secondary btn--sm" aria-disabled="true"
                                      title="<?= Html::encodeAttribute('Not ready: ' . $link->reason) ?>">Start Training</span>
                                <span class="aot-stage aot-stage--blocked" title="<?= Html::encodeAttribute($link->reason) ?>" data-aot-not-ready>Not ready</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($showScore): ?>
                            <?php $latest = $latestResults[$orderKey] ?? null; ?>
                            <td class="aot-strong" data-label="Score" data-aot-score>
                                <?= $latest === null ? '—' : Html::encode(rtrim(rtrim(number_format($latest['score'], 1), '0'), '.')) . '%' ?>
                            </td>
                            <td class="aot-nowrap" data-label="Call Time" data-aot-call-time>
                                <?php
                                // The same attempt as Score: its total connected talk time (all its calls, no idle gaps).
                                $seconds = $latest['callSeconds'] ?? null;
                            ?>
                                <?= $seconds === null ? '—' : Html::encode($seconds >= 3600
                                    ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
                                    : sprintf('%02d:%02d', intdiv($seconds, 60), $seconds % 60)) ?>
                            </td>
                        <?php endif; ?>
                        <td data-label="Results">
                            <?php $counts = $attemptCounts[$orderKey] ?? ['results' => 0, 'attempts' => 0]; ?>
                            <?php if ($counts['results'] > 0): ?>
                                <a class="btn btn--secondary btn--sm" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->resultsRoute, $orderArgs)) ?>" data-aot-results>View Results (<?= $counts['results'] ?>)</a>
                            <?php elseif ($counts['attempts'] > 0): ?>
                                <a class="aot-history-link" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->resultsRoute, $orderArgs)) ?>" data-aot-results>View Attempts (<?= $counts['attempts'] ?>)</a>
                            <?php else: ?>
                                <span class="aot-reason" data-aot-results title="No training on this order yet">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= $this->render(dirname(__DIR__, 2) . '/Web/Shared/_partial/pager', [
        'page' => $query->page,
        'pageCount' => $pageCount,
        'pageUrl' => $pageUrl,
    ]) ?>
</div>
</div>

<dialog class="source-modal aot-dialog aot-provider-dialog" id="aot-provider-dialog" data-practice-dialog aria-labelledby="aot-provider-title">
    <div class="source-modal__head">
        <h2 class="source-modal__title" id="aot-provider-title">AI Tool Settings</h2>
        <a class="source-modal__close" href="<?= Html::encodeAttribute($here) ?>" data-practice-dialog-close aria-label="Close">&times;</a>
    </div>
    <div class="source-modal__body aot-dialog__body">
        <form class="aot-provider-form" method="post" action="<?= Html::encodeAttribute($urlGenerator->generate($surface->agentScope ? 'agent.ai-training.settings' : 'ai-training.settings')) ?>" data-aot-provider-form>
            <?= $csrfField ?>
            <div class="field">
                <label class="field__label" for="aot-provider-select">Select AI Provider</label>
                <select class="field__control" id="aot-provider-select" name="ai_provider" required data-aot-provider-select>
                    <?php foreach ($aiProviders['providers'] as $p): ?>
                        <option value="<?= Html::encodeAttribute($p['id']) ?>"
                                data-model="<?= Html::encodeAttribute($p['model']) ?>"
                                data-configured="<?= $p['configured'] ? '1' : '0' ?>"
                                data-problem="<?= Html::encodeAttribute((string) $p['problem']) ?>"<?= $p['id'] === $currentProvider['id'] ? ' selected' : '' ?>>
                            <?= Html::encode($p['label']) ?><?= $p['configured'] ? '' : ' (not configured)' ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <dl class="aot-provider-form__info">
                <div>
                    <dt>Model</dt>
                    <dd data-aot-provider-model><?= Html::encode($currentProvider['model']) ?></dd>
                </div>
            </dl>
            <p class="field__hint">
                Applies to your new trainings. A training you have already started keeps the provider and model it
                began with, including Continue Training and Call Again.
            </p>
            <p class="alert alert--warning" data-aot-provider-problem<?= $currentProvider['configured'] ? ' hidden' : '' ?>>
                <?= Html::encode($currentProvider['configured'] ? '' : $currentProvider['label'] . ' is not configured on this server. ' . (string) $currentProvider['problem']) ?>
            </p>
            <div class="aot-sync-form__actions">
                <button class="btn btn--secondary" type="button" data-practice-dialog-close>Cancel</button>
                <button class="btn btn--primary" type="submit" data-busy-label="Saving…" data-aot-provider-save>Save Settings</button>
            </div>
        </form>
    </div>
</dialog>

<?php if ($surface->canSync): ?>
    <dialog class="source-modal aot-dialog" id="aot-sync-dialog" data-practice-dialog aria-labelledby="aot-sync-title"
            data-aot-sync
            data-aot-start="<?= Html::encodeAttribute($urlGenerator->generate('ai-training.sync.start')) ?>"
            data-aot-job-url="<?= Html::encodeAttribute($urlGenerator->generate('ai-training.sync.status', ['jobId' => 0])) ?>"
            data-aot-max-dates="<?= $maxDates ?>"
            data-aot-today="<?= Html::encodeAttribute($today) ?>"
            data-aot-active="<?= Html::encodeAttribute(json_encode($activeJobs, JSON_THROW_ON_ERROR)) ?>">
        <div class="source-modal__head">
            <h2 class="source-modal__title" id="aot-sync-title">Sync Order58 Original Orders</h2>
            <a class="source-modal__close" href="<?= Html::encodeAttribute($here) ?>" data-practice-dialog-close aria-label="Close">&times;</a>
        </div>
        <div class="source-modal__body aot-dialog__body">
            <form class="aot-sync-form" data-aot-sync-form novalidate>
                <?= $csrfField ?>
                <p class="field__hint aot-sync-form__hint">
                    One store, at most <?= $maxDates ?> calendar dates with both ends included (for example,
                    1 to <?= $maxDates ?> December). Orders and their details are fetched straight away.
                </p>
                <p class="alert alert--error" data-aot-error="form" hidden></p>
                <div class="field">
                    <label class="field__label" for="aot-sync-store">Store</label>
                    <div class="practice-store" data-practice-store>
                        <select class="field__control practice-store__native" id="aot-sync-store" name="store" required data-practice-store-select>
                            <option value="">Choose a store…</option>
                            <?php foreach ($stores as $store): ?>
                                <option value="<?= $store->accountId ?>"><?= Html::encode($store->label()) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <p class="field__error" data-aot-error="store" hidden></p>
                </div>
                <div class="aot-sync-form__dates">
                    <div class="field">
                        <label class="field__label" for="aot-sync-from">Start date</label>
                        <input class="field__control" type="date" id="aot-sync-from" name="date_from" required max="<?= Html::encodeAttribute($today) ?>">
                    </div>
                    <div class="field">
                        <label class="field__label" for="aot-sync-to">End date</label>
                        <input class="field__control" type="date" id="aot-sync-to" name="date_to" required max="<?= Html::encodeAttribute($today) ?>">
                    </div>
                </div>
                <p class="field__error" data-aot-error="dates" hidden></p>
                <div class="aot-sync-form__actions">
                    <button class="btn btn--secondary" type="button" data-practice-dialog-close>Cancel</button>
                    <button class="btn btn--primary" type="submit" data-aot-submit>Sync Orders</button>
                </div>
            </form>

            <section class="aot-sync-status" aria-live="polite">
                <p class="aot-sync-status__idle" data-aot-idle>
                    Progress appears here as soon as you press Sync Orders: the orders, their details, and
                    anything that could not be fetched.
                </p>
                <div class="aot-sync-status__live" data-aot-live hidden>
                    <div class="aot-sync-status__head">
                        <span class="aot-spinner" data-aot-spinner aria-hidden="true"></span>
                        <h3 class="aot-sync-status__title" data-aot-scope>Synchronising</h3>
                        <span class="badge badge--info" data-aot-badge>Starting</span>
                    </div>
                    <p class="aot-sync-status__stage" data-aot-stage>Fetching orders from Order58…</p>
                    <progress class="aot-sync-status__bar" data-aot-bar max="100"></progress>
                    <dl class="aot-sync-status__counts">
                        <div><dt>Orders received</dt><dd data-aot-field="ordersReceived">0</dd></div>
                        <div><dt>New</dt><dd data-aot-field="ordersInserted">0</dd></div>
                        <div><dt>Updated</dt><dd data-aot-field="ordersUpdated">0</dd></div>
                        <div><dt>Unchanged</dt><dd data-aot-field="ordersUnchanged">0</dd></div>
                        <div><dt>Details saved</dt><dd data-aot-field="itemsSynced">0</dd></div>
                        <div><dt>Details already current</dt><dd data-aot-field="itemsSkipped">0</dd></div>
                        <div><dt>Details waiting</dt><dd data-aot-field="itemsPending">0</dd></div>
                        <div><dt>Failed</dt><dd data-aot-field="itemsFailed">0</dd></div>
                        <div><dt>Skipped</dt><dd data-aot-field="ordersSkipped">0</dd></div>
                    </dl>
                    <p class="alert alert--error aot-sync-status__message" data-aot-message hidden></p>
                    <ul class="aot-sync-status__failed" data-aot-failed hidden></ul>
                    <div class="aot-sync-status__actions" data-aot-done-actions hidden>
                        <button class="btn btn--primary" type="button" data-aot-done>Close and show the orders</button>
                    </div>
                </div>
            </section>
        </div>
    </dialog>

    <div class="aot-toast" data-aot-toast role="status" aria-live="polite" hidden></div>

    <?= $this->render(CaseOrderSyncViews::dialog(), [
        'csrfField' => $csrfField,
        'caseOrderSyncUrl' => $caseOrderSyncUrl,
        'caseOrderStatusUrl' => $caseOrderStatusUrl,
        'caseOrderRun' => $caseOrderRun,
        'caseOrderBlockedReason' => $caseOrderBlockedReason,
        'caseOrderConfirmOpen' => (bool) $caseOrderConfirmOpen,
        'dismissUrl' => $here,
        'returnRoute' => 'ai-training',
        'refreshOnClose' => true,
    ]) ?>
<?php endif; ?>
