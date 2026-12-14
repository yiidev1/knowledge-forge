<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportViews;
use Yiisoft\Html\Html;

/**
 * The header of every AI Training Reports page: title, the tabs, and the shared filters — an ordinary GET form. The
 * everyday filters (period, trainee, store, order type, status) are always visible, with the period shortcuts under
 * them; "More filters" (collapsed unless one of them is set) holds AI customer, original order number, attempt type and score range. The scope filters (who
 * is included, Login as User attempts, order source) appear only when offered ({@see ReportVisibility}); while hidden,
 * their defaults apply. A filter that cannot change the page (the store on a store's page, the trainee search on a
 * trainee's page) is not shown.
 *
 * @var Yiisoft\View\WebView $this
 * @var ReportViews $v
 * @var ReportFilters $filters
 * @var string $tab
 * @var string $title
 * @var string $subtitle
 * @var string $formAction
 * @var array<string, string> $hidden extra parameters the page keeps when the filters are applied
 * @var bool $exportable
 * @var list<array{label: string, from: string, to: string, active: bool}> $presets
 * @var list<array{id: int, label: string}> $storeOptions
 * @var AppTimeZone $timeZone
 * @var bool $showStore
 * @var bool|null $showSearch false on a trainee's own page
 */

$selected = static fn(bool $on): string => $on ? ' selected' : '';
$range = $filters->range;
$showSearch = ($showSearch ?? true) === true;
$mainColumns = $showSearch ? ($showStore ? '' : ' trp-filters__row--no-store') : ($showStore ? ' trp-filters__row--no-search' : ' trp-filters__row--no-store trp-filters__row--no-search');
?>
<div class="page-header trp-head">
    <div>
        <h1 class="page-header__title"><?= Html::encode($title) ?></h1>
        <p class="page-header__subtitle"><?= $subtitle ?></p>
    </div>
    <?php if ($exportable): ?>
        <div class="page-header__actions">
            <a class="btn btn--secondary" href="<?= Html::encodeAttribute($v->csv()) ?>" data-trp-export
               title="Downloads every row of this report with the current filters, as a CSV file that opens in Excel.">Export CSV</a>
        </div>
    <?php endif; ?>
</div>

<nav class="tabbar" role="tablist" aria-label="AI Training Reports">
    <?php foreach ($v->tabs() as $key => [$label]): ?>
        <a class="tab<?= $key === $tab ? ' tab--active' : '' ?>" role="tab" aria-selected="<?= $key === $tab ? 'true' : 'false' ?>"
           href="<?= Html::encodeAttribute($v->tab($key)) ?>" data-trp-tab="<?= Html::encodeAttribute($key) ?>"><?= Html::encode($label) ?></a>
    <?php endforeach; ?>
</nav>

<form class="card trp-filters" method="get" action="<?= Html::encodeAttribute($formAction) ?>" data-trp-filters>
    <div class="trp-filters__row trp-filters__row--main<?= $mainColumns ?>">
        <div class="field trp-filters__date">
            <label class="field__label" for="trp-from">From</label>
            <input class="field__control" type="date" id="trp-from" name="from" value="<?= Html::encodeAttribute($range->from) ?>">
        </div>
        <div class="field trp-filters__date">
            <label class="field__label" for="trp-to">To</label>
            <input class="field__control" type="date" id="trp-to" name="to" value="<?= Html::encodeAttribute($range->to) ?>">
        </div>
        <?php if ($showSearch): ?>
            <div class="field">
                <label class="field__label" for="trp-q">Trainee or agent</label>
                <input class="field__control" type="search" id="trp-q" name="q" maxlength="100" placeholder="Name or username" value="<?= Html::encodeAttribute($filters->search) ?>">
            </div>
        <?php endif; ?>
        <?php if ($showStore): ?>
            <div class="field trp-filters__store">
                <label class="field__label" for="trp-store">Store</label>
                <select class="field__control" id="trp-store" name="store">
                    <option value="">All stores</option>
                    <?php foreach ($storeOptions as $store): ?>
                        <option value="<?= $store['id'] ?>"<?= $selected($filters->store === $store['id']) ?>><?= Html::encode($store['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        <?php endif; ?>
        <div class="field">
            <label class="field__label" for="trp-type">Order type</label>
            <select class="field__control" id="trp-type" name="type">
                <option value="">Any type</option>
                <?php foreach (ReportFilters::ORDER_TYPES as $value => $label): ?>
                    <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->orderType === $value) ?>><?= Html::encode($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label class="field__label" for="trp-status">Status</label>
            <select class="field__control" id="trp-status" name="status">
                <option value="">Any status</option>
                <?php foreach (ReportFilters::STATUSES as $value => $label): ?>
                    <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->status === $value) ?>><?= Html::encode($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="trp-filters__actions">
            <button class="btn btn--primary" type="submit">Apply</button>
            <a class="btn btn--ghost" href="<?= Html::encodeAttribute($formAction) ?>" data-trp-reset>Reset</a>
        </div>
    </div>
    <div class="trp-filters__presets" aria-label="Period">
        <?php foreach ($presets as $preset): ?>
            <a class="filter-chip<?= $preset['active'] ? ' filter-chip--active' : '' ?>"
               href="<?= Html::encodeAttribute($v->here(['from' => $preset['from'], 'to' => $preset['to'], 'page' => null])) ?>"><?= Html::encode($preset['label']) ?></a>
        <?php endforeach; ?>
        <span class="trp-filters__note"><?= $range->wasAdjusted ? 'The dates given could not be used, so the last 30 days are shown. ' : '' ?>Training started, <?= Html::encode($timeZone->zone()->getName()) ?> time</span>
    </div>
    <details class="trp-filters__more"<?= $filters->hasAdvanced() ? ' open' : '' ?>>
        <summary>More filters</summary>
        <div class="trp-filters__row trp-filters__row--more">
            <?php if ($v->showsScopeFilters()): ?>
                <div class="field">
                    <label class="field__label" for="trp-role" title="Administrators' own test attempts are left out unless chosen here">Who is included</label>
                    <select class="field__control" id="trp-role" name="role">
                        <?php foreach (ReportFilters::ROLES as $value => $label): ?>
                            <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->role === $value) ?>><?= Html::encode($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label class="field__label" for="trp-as-user" title="Attempts an administrator made while signed in as the trainee">Login as User attempts</label>
                    <select class="field__control" id="trp-as-user" name="as_user">
                        <option value="">Leave out</option>
                        <?php foreach (ReportFilters::AS_USER as $value => $label): ?>
                            <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->asUser === $value) ?>><?= Html::encode($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label class="field__label" for="trp-source">Order source</label>
                    <select class="field__control" id="trp-source" name="source">
                        <option value="">All sources</option>
                        <?php foreach (ReportFilters::SOURCES as $value => $label): ?>
                            <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->source === $value) ?>><?= Html::encode($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php endif; ?>
            <div class="field">
                <label class="field__label" for="trp-provider">AI customer</label>
                <select class="field__control" id="trp-provider" name="provider">
                    <option value="">OpenAI and Gemini</option>
                    <?php foreach (ReportFilters::PROVIDERS as $value => $label): ?>
                        <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->provider === $value) ?>><?= Html::encode($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="field__label" for="trp-order" title="The number in the Original order column — the order the AI customer placed">Original order number</label>
                <input class="field__control" type="text" inputmode="numeric" pattern="[0-9]*" id="trp-order" name="order" placeholder="e.g. 17806951" value="<?= $filters->order === null ? '' : $filters->order ?>">
            </div>
            <div class="field">
                <label class="field__label" for="trp-attempt" title="First = the trainee's first try at that order; repeat = any later try">Attempt type</label>
                <select class="field__control" id="trp-attempt" name="attempt">
                    <option value="">First and repeat attempts</option>
                    <?php foreach (ReportFilters::ATTEMPT_KINDS as $value => $label): ?>
                        <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->attemptKind === $value) ?>><?= Html::encode($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="field__label" for="trp-recording" title="Every few trainings of each trainee are recorded for review">Recording</label>
                <select class="field__control" id="trp-recording" name="recording">
                    <option value="">All attempts</option>
                    <?php foreach (ReportFilters::RECORDINGS as $value => $label): ?>
                        <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->recording === $value) ?>><?= Html::encode($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field trp-filters__score">
                <label class="field__label" for="trp-score-min" title="Completed trainings whose score is in this range">Score range (%)</label>
                <div class="trp-filters__pair">
                    <input class="field__control" type="number" min="0" max="100" id="trp-score-min" name="score_min" placeholder="From" aria-label="Score from" value="<?= $filters->scoreMin ?? '' ?>">
                    <input class="field__control" type="number" min="0" max="100" id="trp-score-max" name="score_max" placeholder="To" aria-label="Score to" value="<?= $filters->scoreMax ?? '' ?>">
                </div>
            </div>
        </div>
    </details>
    <?php foreach ($hidden as $name => $value): ?>
        <input type="hidden" name="<?= Html::encodeAttribute($name) ?>" value="<?= Html::encodeAttribute($value) ?>">
    <?php endforeach; ?>
</form>
