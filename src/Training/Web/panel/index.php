<?php

declare(strict_types=1);

use App\OrderTesting\Web\MoneyDisplay;
use App\Training\Domain\OrderSource;
use App\Training\Domain\OrderTypeLabel;
use App\Training\Domain\Readiness;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingOrder;
use App\Training\Domain\TrainingOrderQuery;
use App\Training\Domain\TrainingProgress;
use App\Training\Domain\TrainingStore;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * AI Order Training in the Agent and Trainee Panels: pick an order, train on it, see how it went.
 *
 * The same data, addresses, forms and rules as the staff listing (`../index.php`) —
 * only the presentation differs. The hooks the floating panel uses to keep a row current are the same ones
 * (`data-aot-train`, `data-aot-train-label`, `data-aot-stage`, `data-aot-score`), inside a table row.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var TrainingSurface $surface
 * @var TrainingOrderQuery $query
 * @var list<array{order: TrainingOrder, link: Readiness, date: string|null}> $rows
 * @var int $total
 * @var int $pageCount
 * @var list<TrainingStore> $stores
 * @var array<string, array{results: int, attempts: int}> $attemptCounts
 * @var array<string, array{stage: ?string, results: int, last: ?string}> $trainingStates
 * @var array<string, array{score: float, callSeconds: ?int, attemptId: string}> $latestResults the latest scored attempt per order: its score and its own call time
 * @var array{current: string, providers: list<array{id: string, label: string, model: string, configured: bool, problem: ?string}>} $aiProviders
 * @var array{not_started: int, in_progress: int, completed: int, cancelled: int} $progressCounts orders per status under the other filters
 * @var array{trainings: int, averageScore: ?float, averageCallSeconds: ?int, unfinished: int} $summary the reader's own training so far (no filter)
 */

$assetManager->register(TrainingAsset::class);
$this->setTitle('AI Order Training');

$csrfField = (string) $csrf->hiddenInput();
$indexUrl = $urlGenerator->generate($surface->indexRoute);
$url = static fn(array $params): string => $indexUrl . ($params === [] ? '' : '?' . http_build_query($params));
$filters = $query->toParams();
$pageUrl = static fn(int $page): string => $url($filters + ($page > 1 ? ['page' => $page] : []));
$without = static fn(string ...$keys): string => $url(array_diff_key($filters, array_flip($keys)));
$progress = $query->progress?->progress;

$money = static function (?string $value): string {
    $shown = MoneyDisplay::amount($value);

    return $shown === null ? '—' : '$' . Html::encode($shown);
};
$clock = static fn(int $s): string => $s >= 3600
    ? sprintf('%d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60)
    : sprintf('%02d:%02d', intdiv($s, 60), $s % 60);
$percent = static fn(float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.') . '%';
// The query's dates are already real calendar dates (TrainingOrderQuery).
$day = static fn(string $date): string => (new DateTimeImmutable($date))->format('M j, Y');

$currentProvider = $aiProviders['providers'][0];
foreach ($aiProviders['providers'] as $candidate) {
    if ($candidate['id'] === $aiProviders['current']) {
        $currentProvider = $candidate;
    }
}

// The filters in use, each with the address that drops only it. "Original Orders" is the default source.
$storeName = null;
foreach ($stores as $store) {
    if ($store->accountId === $query->store) {
        $storeName = $store->label();
    }
}
$active = [];
if ($query->orderNumber !== null) {
    $active[] = ['Order #' . $query->orderNumber, $without('order')];
}
if ($query->store !== null) {
    $active[] = ['Restaurant: ' . ($storeName ?? '#' . $query->store), $without('store')];
}
if ($query->type !== null) {
    $active[] = [OrderTypeLabel::filterOptions()[$query->type] ?? $query->type, $without('type')];
}
if ($query->source !== OrderSource::Original) {
    $active[] = ['Source: ' . $query->source->label(), $without('source')];
}
if ($query->dateFrom !== null) {
    $active[] = ['From ' . $day($query->dateFrom), $without('date_from')];
}
if ($query->dateTo !== null) {
    $active[] = ['To ' . $day($query->dateTo), $without('date_to')];
}
$advancedOpen = $query->source !== OrderSource::Original || $query->dateFrom !== null || $query->dateTo !== null
    || $query->perPage !== TrainingOrderQuery::DEFAULT_PAGE_SIZE;
// Clearing the filters keeps the chosen status tab: the tabs are their own control.
$clearUrl = $url($progress === null ? [] : ['training' => $progress->value]);

$tabs = [[null, 'All Orders', array_sum($progressCounts)]];
foreach (TrainingProgress::cases() as $case) {
    // Cancelled is rare: offered only when there is one (or when it is what is being shown).
    if ($case !== TrainingProgress::Cancelled || $progressCounts['cancelled'] > 0 || $progress === $case) {
        $tabs[] = [$case, $case->label(), $progressCounts[$case->value]];
    }
}
$first = $total === 0 ? 0 : $query->offset() + 1;
$last = min($total, $query->offset() + $query->perPage);
$newcomer = $summary['trainings'] === 0;
?>
<div class="aot tr-page" data-aot data-tr-listing>
<header class="tr-head">
    <div>
        <h1 class="tr-head__title">AI Order Training</h1>
        <p class="tr-head__lead">Practice real restaurant phone orders with an AI customer and improve your accuracy and customer service.</p>
    </div>
    <button class="btn btn--secondary tr-settings" type="button" data-practice-dialog-open="aot-provider-dialog" data-aot-provider-open
            data-aot-provider-current="<?= Html::encodeAttribute($currentProvider['id']) ?>">
        AI Tool Settings
        <span class="tr-settings__now"><?= Html::encode($currentProvider['label']) ?><?= $currentProvider['configured'] ? '' : ' — not available' ?></span>
    </button>
</header>

<?php if (!$newcomer || $summary['unfinished'] > 0): ?>
    <dl class="tr-stats" data-tr-stats>
        <?php if ($summary['unfinished'] > 0): ?>
            <div class="tr-stats__todo" data-tr-resume>
                <dt>Unfinished trainings</dt>
                <dd data-tr-stat="unfinished"><?= number_format($summary['unfinished']) ?>
                    <?php if ($progress !== TrainingProgress::InProgress): ?><a href="<?= Html::encodeAttribute($url(['source' => OrderSource::All->value, 'training' => TrainingProgress::InProgress->value])) ?>">Continue<span class="util-visually-hidden"> an unfinished training</span></a><?php endif; ?></dd>
            </div>
        <?php endif; ?>
        <div><dt>Trainings completed</dt><dd data-tr-stat="trainings"><?= number_format($summary['trainings']) ?></dd></div>
        <div><dt>Average score</dt><dd data-tr-stat="score"><?= $summary['averageScore'] === null ? '—' : Html::encode($percent($summary['averageScore'])) ?></dd></div>
        <div><dt>Average call time</dt><dd data-tr-stat="call"><?= $summary['averageCallSeconds'] === null ? '—' : Html::encode($clock($summary['averageCallSeconds'])) ?></dd></div>
    </dl>
<?php endif; ?>

<details class="tr-guide" data-tr-guide<?= $newcomer ? ' open' : '' ?>>
    <summary><span data-tr-guide-title>How a training works</span></summary>
    <ol class="tr-guide__steps">
        <li data-tr-step="talk">
            <strong>Talk to the customer</strong>
            <span class="tr-resting">Press <em>Start Training</em> and allow the microphone. The call opens in a small window: greet the customer first, then ask for everything you need.</span>
            <span class="tr-running">Greet the customer first. Ask for each item with its size and extras, pickup or delivery, name, phone and payment, then read the order back.</span>
        </li>
        <li data-tr-step="enter">
            <strong>Enter the order</strong>
            <span class="tr-resting">An Order58 window opens beside the call. Type in what the customer says, read the order back, then submit it.</span>
            <span class="tr-running">Type what you hear into the Order58 window, then submit it there. The call keeps running while you type.</span>
        </li>
        <li data-tr-step="score">
            <strong>See your score</strong>
            When your order arrives, the call ends and your result opens here by itself.
        </li>
    </ol>
</details>

<section class="card aot-list tr-orders" aria-label="Training orders">
    <nav class="tr-tabs" aria-label="Training status">
        <?php foreach ($tabs as [$case, $label, $count]): ?>
            <a class="tr-tabs__tab" href="<?= Html::encodeAttribute($url(($case === null ? [] : ['training' => $case->value]) + array_diff_key($filters, ['training' => 1]))) ?>"
               data-tr-tab="<?= $case === null ? 'all' : Html::encodeAttribute($case->value) ?>"<?= $progress === $case ? ' aria-current="page"' : '' ?>><?= Html::encode($label) ?> <span class="tr-tabs__count"><?= number_format($count) ?></span></a>
        <?php endforeach; ?>
    </nav>

    <form class="tr-filters" method="get" action="<?= Html::encodeAttribute($indexUrl) ?>" data-aot-filters>
        <?php if ($progress !== null): ?><input type="hidden" name="training" value="<?= Html::encodeAttribute($progress->value) ?>"><?php endif; ?>
        <div class="field">
            <label class="field__label" for="aot-filter-order">Order number</label>
            <input class="field__control" type="search" id="aot-filter-order" name="order" inputmode="numeric" pattern="[0-9]*" autocomplete="off"
                   title="Digits only, for example 17161771" placeholder="Search, e.g. 17161771" value="<?= Html::encodeAttribute($query->orderNumber === null ? '' : (string) $query->orderNumber) ?>">
        </div>
        <div class="field">
            <label class="field__label" for="aot-filter-store">Restaurant</label>
            <div class="practice-store" data-practice-store>
                <select class="field__control practice-store__native" id="aot-filter-store" name="store" data-practice-store-select>
                    <option value="">All restaurants</option>
                    <?php foreach ($stores as $store): ?>
                        <option value="<?= $store->accountId ?>"<?= $query->store === $store->accountId ? ' selected' : '' ?>><?= Html::encode($store->label()) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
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
        <div class="tr-filters__actions">
            <button class="btn btn--primary" type="submit">Apply filters</button>
        </div>
        <details class="tr-more"<?= $advancedOpen ? ' open' : '' ?>>
            <summary>More filters</summary>
            <div class="tr-more__fields">
                <div class="field">
                    <label class="field__label" for="aot-filter-source">Order source</label>
                    <select class="field__control" id="aot-filter-source" name="source">
                        <?php foreach ([OrderSource::Original, OrderSource::Case, OrderSource::All] as $source): ?>
                            <option value="<?= $source->value ?>"<?= $query->source === $source ? ' selected' : '' ?>><?= Html::encode($source->label()) ?></option>
                        <?php endforeach; ?>
                    </select>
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
                    <label class="field__label" for="aot-filter-size">Orders per page</label>
                    <select class="field__control" id="aot-filter-size" name="per_page">
                        <?php foreach (TrainingOrderQuery::PAGE_SIZES as $size): ?>
                            <option value="<?= $size ?>"<?= $query->perPage === $size ? ' selected' : '' ?>><?= $size ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
        </details>
    </form>

    <?php if ($active !== []): ?>
        <ul class="tr-chips" aria-label="Filters in use" data-tr-chips>
            <?php foreach ($active as [$label, $remove]): ?>
                <li><a class="tr-chip" href="<?= Html::encodeAttribute($remove) ?>" aria-label="<?= Html::encodeAttribute('Remove filter: ' . $label) ?>"><?= Html::encode($label) ?> <span aria-hidden="true">&times;</span></a></li>
            <?php endforeach; ?>
            <li><a class="tr-chips__clear" href="<?= Html::encodeAttribute($clearUrl) ?>" data-tr-clear>Clear all filters</a></li>
        </ul>
    <?php endif; ?>

    <?php if ($total > 0): ?>
        <p class="aot-list__summary" role="status">Showing <?= number_format($first) ?>–<?= number_format($last) ?> of <?= number_format($total) ?> <?= $total === 1 ? 'order' : 'orders' ?>, newest first.</p>
        <div class="table-wrap aot-table-wrap">
            <table class="table aot-table tr-table">
                <colgroup>
                    <col class="tr-col-order"><col class="tr-col-store"><col class="tr-col-type"><col class="tr-col-total"><col class="tr-col-status"><col class="tr-col-score"><col class="tr-col-history"><col class="tr-col-action">
                </colgroup>
                <thead>
                    <tr>
                        <th scope="col">Order</th>
                        <th scope="col">Restaurant</th>
                        <th scope="col">Type</th>
                        <th scope="col" title="The original order's final total">Amount</th>
                        <th scope="col">Status</th>
                        <th scope="col" title="Your latest completed training on this order">Latest score</th>
                        <th scope="col">History</th>
                        <th scope="col">Training</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <?php
                        $order = $row['order'];
                        $orderArgs = ['source' => $order->source->value, 'sourceId' => $order->accountId, 'orderId' => $order->sourceOrderId];
                        $orderKey = $order->source->value . '|' . $order->accountId . '|' . $order->sourceOrderId;
                        $mine = $trainingStates[$orderKey] ?? null;
                        $standing = TrainingProgress::ofState($mine);
                        // The button reads exactly as on the staff listing (the session is reused either way).
                        $stage = $mine['stage'] ?? null;
                        $trainLabel = $stage !== null && $stage !== 'READY' ? 'Continue Training'
                            : ($stage === null && ($mine['results'] ?? 0) > 0 ? 'Train Again' : 'Start Training');
                        $trainClass = match ($trainLabel) {
                            'Continue Training' => 'btn--primary',
                            'Train Again' => 'btn--secondary',
                            default => 'btn--secondary tr-start',
                        };
                        $chip = match ($standing) {
                            TrainingProgress::InProgress => (string) $stage,
                            TrainingProgress::Completed => 'COMPLETED',
                            TrainingProgress::Cancelled => 'CANCELLED',
                            TrainingProgress::NotStarted => null,
                        };
                        $latest = $latestResults[$orderKey] ?? null;
                        $counts = $attemptCounts[$orderKey] ?? ['results' => 0, 'attempts' => 0];
                        $resultsUrl = $urlGenerator->generate($surface->resultsRoute, $orderArgs);
                        ?>
                        <tr>
                            <td data-label="Order">
                                <span class="aot-strong">#<?= Html::encode((string) $order->sourceOrderId) ?></span>
                                <?php if ($row['date'] !== null): ?><span class="aot-order-date"><?= Html::encode($row['date']) ?></span><?php endif; ?>
                            </td>
                            <td data-label="Restaurant"><?= Html::encode($order->storeName !== '' ? $order->storeName : 'Store #' . $order->accountId) ?></td>
                            <td data-label="Type"><?= Html::encode(OrderTypeLabel::label($order->type)) ?></td>
                            <td class="aot-nowrap aot-amount" data-label="Amount" data-aot-total><?= $money($order->totalAmount) ?></td>
                            <td data-label="Status" data-tr-status>
                                <?php if ($chip === null): ?>
                                    <span class="aot-stage aot-stage--none" data-tr-rest><?= Html::encode(TrainingAttempt::listLabel('READY')) ?></span>
                                <?php else: ?>
                                    <span class="aot-stage aot-stage--<?= Html::encodeAttribute(strtolower($chip)) ?>" data-aot-stage><?= Html::encode(TrainingAttempt::listLabel($chip)) ?></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="Latest score">
                                <span class="aot-strong" data-aot-score><?= $latest === null ? '—' : Html::encode($percent($latest['score'])) ?></span>
                                <?php if ($latest !== null): ?>
                                    <span class="tr-sub">Call <span data-aot-call-time><?= $latest['callSeconds'] === null ? '—' : Html::encode($clock($latest['callSeconds'])) ?></span></span>
                                <?php endif; ?>
                            </td>
                            <td data-label="History">
                                <?php if ($counts['results'] > 0): ?>
                                    <a href="<?= Html::encodeAttribute($resultsUrl) ?>" data-aot-results>View Results (<?= $counts['results'] ?>)</a>
                                <?php elseif ($counts['attempts'] > 0): ?>
                                    <a href="<?= Html::encodeAttribute($resultsUrl) ?>" data-aot-results>View Attempts (<?= $counts['attempts'] ?>)</a>
                                <?php else: ?>
                                    <span class="tr-none" data-aot-results>No attempts yet</span>
                                <?php endif; ?>
                            </td>
                            <td class="aot-train-cell" data-label="Training">
                                <?php if ($row['link']->isReady()): ?>
                                    <form method="post" action="<?= Html::encodeAttribute($urlGenerator->generate($surface->trainRoute, $orderArgs)) ?>" data-aot-train>
                                        <?= $csrfField ?>
                                        <button class="btn <?= $trainClass ?> btn--sm" type="submit"><span data-aot-train-label><?= Html::encode($trainLabel) ?></span><span class="util-visually-hidden">, order <?= Html::encode((string) $order->sourceOrderId) ?></span></button>
                                    </form>
                                <?php else: ?>
                                    <span class="tr-none" data-aot-not-ready>Not available: <?= Html::encode($row['link']->reason) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="tr-empty" data-tr-empty role="status">
            <?php if ($active !== []): ?>
                <h2>No orders match these filters</h2>
                <p>Try another restaurant, order number or date range.</p>
                <a class="btn btn--secondary" href="<?= Html::encodeAttribute($clearUrl) ?>">Clear all filters</a>
            <?php elseif ($progress === TrainingProgress::InProgress): ?>
                <h2>Nothing left unfinished</h2>
                <p>A training you stop before submitting the order waits for you here.</p>
                <a class="btn btn--primary" href="<?= Html::encodeAttribute($url(['training' => TrainingProgress::NotStarted->value])) ?>">Choose a new order</a>
            <?php elseif ($progress === TrainingProgress::Completed): ?>
                <h2>No completed orders yet</h2>
                <p>Finish a training and the order appears here with your score.</p>
                <a class="btn btn--primary" href="<?= Html::encodeAttribute($url(['training' => TrainingProgress::NotStarted->value])) ?>">Choose an order</a>
            <?php elseif ($progress === TrainingProgress::NotStarted && array_sum($progressCounts) > 0): ?>
                <h2>You have trained on every order</h2>
                <p>Open the Completed tab to train on one again.</p>
            <?php elseif ($progress !== null): ?>
                <h2>No orders here</h2>
                <a class="btn btn--secondary" href="<?= Html::encodeAttribute($indexUrl) ?>">Show all orders</a>
            <?php else: ?>
                <h2>No training orders available yet</h2>
                <p>Your administrator adds them. Please check back later.</p>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <?= $this->render(dirname(__DIR__, 3) . '/Web/Shared/_partial/pager', [
        'page' => $query->page,
        'pageCount' => $pageCount,
        'pageUrl' => $pageUrl,
    ]) ?>
</section>
</div>

<?= $this->render(dirname(__DIR__) . '/_provider-dialog', [
    'aiProviders' => $aiProviders,
    'currentProvider' => $currentProvider,
    'settingsUrl' => $urlGenerator->generate('agent.ai-training.settings'),
    'closeUrl' => $pageUrl($query->page),
    'csrfField' => $csrfField,
]) ?>
