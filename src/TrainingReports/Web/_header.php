<?php

declare(strict_types=1);

use App\Shared\Application\Time\AppTimeZone;
use App\TrainingReports\Domain\ReportFilters;
use App\TrainingReports\Web\ReportViews;
use Yiisoft\Html\Html;

/**
 * The header of every AI Training Reports page: title, the tabs, and the shared filters — an ordinary GET form. The
 * everyday filters (period, trainee, store, order type, status) are always visible; the rest (who is included, AI
 * customer, order number, source, first/repeat, score range, Login as User attempts) sit under "More filters".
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
 */

$selected = static fn(bool $on): string => $on ? ' selected' : '';
$range = $filters->range;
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
    <div class="trp-filters__presets" aria-label="Period">
        <?php foreach ($presets as $preset): ?>
            <a class="filter-chip<?= $preset['active'] ? ' filter-chip--active' : '' ?>"
               href="<?= Html::encodeAttribute($v->here(['from' => $preset['from'], 'to' => $preset['to'], 'page' => null])) ?>"><?= Html::encode($preset['label']) ?></a>
        <?php endforeach; ?>
    </div>
    <div class="trp-filters__row trp-filters__row--main<?= $showStore ? '' : ' trp-filters__row--no-store' ?>">
        <div class="field trp-filters__date">
            <label class="field__label" for="trp-from">From</label>
            <input class="field__control" type="date" id="trp-from" name="from" value="<?= Html::encodeAttribute($range->from) ?>">
        </div>
        <div class="field trp-filters__date">
            <label class="field__label" for="trp-to">To</label>
            <input class="field__control" type="date" id="trp-to" name="to" value="<?= Html::encodeAttribute($range->to) ?>">
        </div>
        <div class="field">
            <label class="field__label" for="trp-q">Trainee or agent</label>
            <input class="field__control" type="search" id="trp-q" name="q" maxlength="100" placeholder="Name or username" value="<?= Html::encodeAttribute($filters->search) ?>">
        </div>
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
                <option value="">Pickup and delivery</option>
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
    <details class="trp-filters__more"<?= $filters->hasAdvanced() ? ' open' : '' ?>>
        <summary>More filters</summary>
        <div class="trp-filters__row">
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
                <label class="field__label" for="trp-provider">AI customer</label>
                <select class="field__control" id="trp-provider" name="provider">
                    <option value="">OpenAI and Gemini</option>
                    <?php foreach (ReportFilters::PROVIDERS as $value => $label): ?>
                        <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->provider === $value) ?>><?= Html::encode($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="field__label" for="trp-order">Order number</label>
                <input class="field__control" type="text" inputmode="numeric" pattern="[0-9]*" id="trp-order" name="order" value="<?= $filters->order === null ? '' : $filters->order ?>">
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
            <div class="field">
                <label class="field__label" for="trp-attempt" title="First = the trainee's first try at that order">Attempt</label>
                <select class="field__control" id="trp-attempt" name="attempt">
                    <option value="">First and repeat</option>
                    <?php foreach (ReportFilters::ATTEMPT_KINDS as $value => $label): ?>
                        <option value="<?= Html::encodeAttribute($value) ?>"<?= $selected($filters->attemptKind === $value) ?>><?= Html::encode($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field trp-filters__score">
                <label class="field__label" for="trp-score-min">Score from–to (%)</label>
                <div class="trp-filters__pair">
                    <input class="field__control" type="number" min="0" max="100" id="trp-score-min" name="score_min" aria-label="Score from" value="<?= $filters->scoreMin ?? '' ?>">
                    <input class="field__control" type="number" min="0" max="100" id="trp-score-max" name="score_max" aria-label="Score to" value="<?= $filters->scoreMax ?? '' ?>">
                </div>
            </div>
        </div>
    </details>
    <?php foreach ($hidden as $name => $value): ?>
        <input type="hidden" name="<?= Html::encodeAttribute($name) ?>" value="<?= Html::encodeAttribute($value) ?>">
    <?php endforeach; ?>
    <p class="trp-filters__note">Dates are when the training started (<?= Html::encode($timeZone->zone()->getName()) ?> time)<?= $range->wasAdjusted ? '. The dates given could not be used, so the last 30 days are shown' : '' ?>.</p>
</form>
