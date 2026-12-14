<?php

declare(strict_types=1);

use App\OrderTesting\Application\Comparison\ComparisonScorer;
use App\OrderTesting\Application\Comparison\ScoringPolicy;
use App\OrderTesting\Web\UnifiedScoringExplained;
use App\OrderTesting\Domain\Comparison\ComparisonScore;
use App\OrderTesting\Domain\Comparison\ComparisonSection;
use App\OrderTesting\Domain\Comparison\ComparisonStatus;
use App\OrderTesting\Domain\Comparison\FieldComparison;
use App\OrderTesting\Domain\Comparison\ItemComparison;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\NormalizedOrder;
use App\OrderTesting\Domain\Comparison\OrderComparison;
use App\OrderTesting\Domain\Comparison\SectionScore;
use App\OrderTesting\Domain\DemoOrder;
use App\OrderTesting\Web\DemoOrdersAsset;
use App\OrderTesting\Web\MoneyDisplay;
use App\OrderTesting\Web\PaymentDisplay;
use App\OrderTesting\Web\VerdictWords;
use App\Training\Application\Voice\CallMetrics;
use App\Training\Domain\CallRecording;
use App\Training\Domain\TrainingAttempt;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * One AI Order Training attempt as an order comparison: the order the AI customer placed (the attempt's own
 * expected order) beside the Practice Order the trainee entered — laid out exactly as Manage Orders lays out
 * a demo order beside its original.
 *
 * ## A copy of the Manage Orders comparison, isolated on purpose
 *
 * Everything below the header is the Manage Orders comparison page's markup and its display helpers, read
 * from the same `OrderComparison` (built by `TrainingScorer::comparison()`, the engine both modules share)
 * and styled by the same stylesheet (`DemoOrdersAsset`). It is a copy rather than an include because that
 * page builds its own Manage Orders links and shows the Manage Orders weighting; changing it to serve this
 * module too would have meant editing a page this module must leave untouched.
 *
 * What differs is AI Order Training's own: the links stay inside this module, the attempt (trainee, role,
 * date, call) is described, and the overall figure is the **training score** — the Order items and Order
 * details sections only, exactly as `TrainingScorer::score()` computes it and the results list shows it.
 * Customer details and the delivery address are made up by the AI customer, so they are shown and labelled
 * "Not scored" (tooltip: not part of the training score) rather than scored.
 *
 * @var Yiisoft\View\WebView $this
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var TrainingSurface $surface
 * @var TrainingAttempt $attempt
 * @var string $storeName
 * @var DemoOrder|null $demo the matched Practice Order; null until the attempt is completed
 * @var OrderComparison|null $comparison
 * @var array{score: ?float, full: ComparisonScore, version: int}|null $score
 * @var bool $showSectionScores whether each section's own percentage is printed (ResultsController::SHOW_SECTION_SCORES)
 * @var bool $ownPanel read in the Agent or the Trainee Panel: plain wording, and the way back to the training
 * @var list<array{kind: 'missed'|'added'|'different', what: string, field: ?string, expected: ?string, entered: ?string}>|null $findings the Agent and Trainee Panels only: what differed, in words (null for every other reader, and when the items could not be compared)
 * @var list<array{call: int, status: string, seconds: ?int, startedAt: DateTimeImmutable, url: ?string}> $recordings the training's call recordings — administrators only (empty for everybody else)
 */

$assetManager->register(TrainingAsset::class);
$assetManager->register(DemoOrdersAsset::class);
$this->setParameter('wideContent', true);

$sourceId = $attempt->accountId;
$resultsUrl = $urlGenerator->generate($surface->resultsRoute, [
    'source' => $attempt->source->value,
    'sourceId' => $attempt->accountId,
    'orderId' => $attempt->sourceOrderId,
]);
$this->setTitle('Training result — order #' . $attempt->sourceOrderId);
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Order Training', 'route' => $surface->indexRoute],
    [
        'label' => 'Results — order #' . $attempt->sourceOrderId,
        'route' => $surface->resultsRoute,
        'arguments' => ['source' => $attempt->source->value, 'sourceId' => $attempt->accountId, 'orderId' => $attempt->sourceOrderId],
    ],
    ['label' => 'Attempt by ' . ($attempt->actorName !== '' ? $attempt->actorName : 'trainee')],
]);

$roleLabel = ucfirst(strtolower($attempt->actorType));
$callLabel = $attempt->callSeconds === null ? '—' : sprintf('%d:%02d', intdiv($attempt->callSeconds, 60), $attempt->callSeconds % 60);
// Which AI voiced the customer (the attempt's own record; older attempts have no model recorded), and — when the
// browser measured it — how long the trainee waited for the customer's answers over all calls of this attempt.
$aiCustomer = 'AI provider: ' . TrainingAttempt::providerLabel($attempt->aiProvider) . ' · AI model: ' . ($attempt->aiModel ?? 'not recorded');
$aiLatencies = [];
foreach ($attempt->callMetrics() as $callMetrics) {
    foreach ((array) ($callMetrics['latencyMs'] ?? []) as $ms) {
        if (is_numeric($ms)) {
            $aiLatencies[] = (float) $ms;
        }
    }
}
$aiSummary = CallMetrics::summary($aiLatencies);
$aiTiming = $aiSummary['n'] === 0 ? '' : sprintf('response time median %.1f s, p95 %.1f s (%d answers)', ($aiSummary['median'] ?? 0) / 1000, ($aiSummary['p95'] ?? 0) / 1000, $aiSummary['n']);

/** The conversation, kept from the earlier result page: shown under the comparison, or alone. */
$transcript = function () use ($attempt): string {
    if ($attempt->transcript === []) {
        return '';
    }

    $out = '<details class="card aot-transcript-card"><summary class="aot-strong">Conversation</summary>'
        . '<ol class="aot-call__transcript aot-call__transcript--review">';

    foreach ($attempt->transcript as $line) {
        if (!is_array($line)) {
            continue;
        }

        $who = ($line['role'] ?? '') === 'customer' ? 'customer' : 'agent';
        $out .= '<li class="aot-msg aot-msg--' . $who . '"><div class="aot-msg__bubble"><span class="aot-msg__who">'
            . ($who === 'customer' ? 'Customer' : Html::encode($attempt->actorName !== '' ? $attempt->actorName : 'Trainee'))
            . '</span><span class="aot-msg__text">' . Html::encode((string) ($line['text'] ?? '')) . '</span></div></li>';
    }

    return $out . '</ol></details>';
};

/**
 * The training's call recordings (every Nth training of a person is recorded; administrators only — the controller
 * passes none to anybody else): each call in order, with the browser's own player (play/pause, time, length, seek,
 * volume), a playback-speed choice and a download link. The audio comes from an administrator-only report route.
 */
$recordingSection = function () use ($recordings): string {
    if ($recordings === []) {
        return '';
    }

    $many = count($recordings) > 1;
    $out = '<section class="card aot-recording" id="aot-recording" data-aot-recording><h2 class="aot-recording__title">Training call recording</h2>';

    foreach ($recordings as $r) {
        $label = ($many ? 'Call ' . $r['call'] . ' · ' : '') . $r['startedAt']->format('M j, Y g:i A') . ' UTC'
            . ($r['seconds'] !== null ? ' · ' . sprintf('%02d:%02d', intdiv($r['seconds'], 60), $r['seconds'] % 60) : '')
            . ($r['status'] === CallRecording::PARTIAL ? ' · partial (the end of the call was not saved)' : '');
        $out .= '<div class="aot-recording__call" data-aot-recording-call="' . $r['call'] . '"><p class="aot-recording__label">' . Html::encode($label) . '</p>';

        if ($r['url'] !== null) {
            $out .= '<audio class="aot-recording__player" controls preload="metadata" src="' . Html::encodeAttribute($r['url']) . '" data-aot-recording-player></audio>'
                . '<div class="aot-recording__tools"><label class="aot-recording__speed">Speed '
                . '<select data-aot-recording-speed aria-label="Playback speed">'
                . '<option value="0.75">0.75×</option><option value="1" selected>1×</option><option value="1.25">1.25×</option><option value="1.5">1.5×</option><option value="2">2×</option>'
                . '</select></label> <a class="btn btn--secondary btn--sm" href="' . Html::encodeAttribute($r['url'] . '?download=1') . '">Download</a></div>';
        } else {
            $out .= '<p class="aot-recording__status">' . ($r['status'] === CallRecording::RECORDING
                ? 'The recording of this call is still being saved.'
                : 'No usable recording was saved for this call.') . '</p>';
        }

        $out .= '</div>';
    }

    return $out . '</section>';
};

if ($comparison === null || $score === null || $demo === null) {
    // Not completed yet (or its Practice Order can no longer be read): the earlier page's own words.
?>
    <div class="aot" data-aot>
        <div class="page-header">
            <div>
                <h1 class="page-header__title">Training result</h1>
                <p class="page-header__subtitle"><?= Html::encode($storeName) ?> · Order #<?= Html::encode((string) $attempt->sourceOrderId) ?><?php if ($ownPanel): ?></p><?php else: ?> · <?= Html::encode($attempt->actorName) ?> · <span data-aot-result-provider><?= Html::encode($aiCustomer) ?></span></p><?php endif; ?>

            </div>
            <div class="page-header__actions">
                <a class="btn btn--secondary" href="<?= Html::encodeAttribute($resultsUrl) ?>">All attempts</a>
                <a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">AI Order Training</a>
            </div>
        </div>
        <div class="card">
            <p class="aot-empty">
                <?= $attempt->status === 'AWAITING'
                    ? 'Awaiting Practice Order — the submitted order has not been matched yet. Open the training and press Finish Training again.'
                    : ($attempt->status === 'COMPLETED'
                        ? 'The Practice Order this training was scored against can no longer be read, so the comparison cannot be shown.'
                        : 'This training has not been completed yet, so there is no result to show.') ?>
            </p>
            <?php if ($ownPanel && $attempt->isOpen()): ?>
            <p class="tr-continue"><a class="btn btn--primary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute) . '?' . http_build_query(['source' => $attempt->source->value, 'store' => $attempt->accountId, 'order' => $attempt->sourceOrderId])) ?>">Continue this order</a></p>
            <?php endif; ?>
        </div>
        <?= $recordingSection() ?>
        <?= $transcript() ?>
    </div>
<?php
    return;
}

// From here on the Manage Orders comparison, fed the training figures.
$trainingScore = $score['score'];
/** Version 2 = the unified scoring (all four sections, the same figure Manage Orders shows); 1 = earlier. */
$unified = ($score['version'] ?? ScoringPolicy::V1) === ScoringPolicy::V2;
$score = $score['full'];
$referenceOnly = $unified ? ScoringPolicy::REFERENCE_ONLY : [];
/** Version 2: a unit or order note the original does not have is counted as wrong — and worded so. */
$countedExtra = static fn(FieldComparison $f): bool => $unified && ComparisonScorer::unifiedExtraCounts($f);

$receiptUrl = $urlGenerator->generate($surface->receiptRoute, ['attemptId' => $attempt->publicId]);

/**
 * The sections the score is made of. Version 2: all four (the unified scoring). Version 1 (results scored
 * before it went live): Order items and Order details only, weighted 90 : 40 — 69.23% and 30.77% when both
 * could be scored; at the time the AI customer made up the customer details and the address.
 */
$trainingSections = $unified
    ? [ComparisonScorer::CUSTOMER, ComparisonScorer::ORDER, ComparisonScorer::ADDRESS, ComparisonScorer::ITEMS]
    : [ComparisonScorer::ORDER, ComparisonScorer::ITEMS];
$notInTraining = '<span class="ot-sscore ot-sscore--none" title="'
    . Html::encode('Not part of the earlier training score (v1): the AI customer made these details up at the time.')
    . '"><span class="ot-sscore__value">Not scored</span></span>';
/** Version 1's real shares of the training score (the badge tooltips once printed Manage Orders' shares). */
$v1Shares = [];

if (!$unified) {
    $v1Weights = [ComparisonScorer::ITEMS => 90.0, ComparisonScorer::ORDER => 40.0];
    $v1Total = 0.0;

    foreach ($v1Weights as $t => $w) {
        $v1Total += $score->section($t)?->percent !== null ? $w : 0.0;
    }

    foreach ($v1Weights as $t => $w) {
        $v1Shares[$t] = $v1Total > 0 && $score->section($t)?->percent !== null ? $w / $v1Total * 100 : 0.0;
    }
}

/** A value as the document recorded it, or an explicit blank. Never guessed at, never reformatted. */
$value = static fn(?string $v): string => $v === null || $v === ''
    ? '<span class="util-muted">&mdash;</span>'
    : Html::encode($v);

/**
 * An amount as a person reads it: two decimals, from the formatter the receipt uses too. Display only —
 * every verdict and score on this page was decided on the amount as stored.
 */
$amount = static fn(?string $v): string => $value(MoneyDisplay::amount($v));

/**
 * The verdict beside a demo value: words, never a symbol.
 *
 * A match prints nothing a sighted reader sees — the page reads as agreement unless something says
 * otherwise, so the few rows that differ are the ones that stand out. A screen reader still hears
 * "Match". Everything else is a short label, because "missing" and "different" are not the same thing
 * and a symbol could not say which.
 *
 * A line item is headed by the verdict the score gave it, not the comparator's: a line whose only
 * difference is its unit price scored as a match, and reads as one. See `ComparisonScorer::itemVerdict()`.
 * The words are shared with the receipt page — see {@see VerdictWords} for why a product and a field
 * only the demo has are worded differently.
 */
$verdict = static function (FieldComparison|ItemComparison $c): string {
    $status = $c instanceof ItemComparison ? ComparisonScorer::itemVerdict($c) : $c->status;
    $words = $c instanceof ItemComparison ? VerdictWords::item($status) : VerdictWords::field($status);

    if ($status === ComparisonStatus::Match) {
        return '<span class="util-visually-hidden">' . Html::encode($words) . '</span>';
    }

    return '<span class="ot-mark ot-mark--' . Html::encode($status->modifier()) . '">'
        . Html::encode($words) . '</span>';
};

/**
 * A row shown for reference and counted by nothing: said so, quietly, where a verdict would sit.
 *
 * Printed beside every demo unit price and every demo Options list, whether or not it matches, so a
 * reader is never left to take a difference there for a mistake the score charged.
 */
$notScored = '<span class="ot-mark ot-mark--note">Not scored</span>';

/**
 * Line-item rows the score never reads, shown for reference only.
 *
 * The unit price is the menu's, not the trainee's. Options is every addition and combination of the
 * line in one list, so it repeats the two rows below it; judging it as well would print one modifier
 * mistake as two findings.
 */
$referenceItemFields = ['Unit price', 'Options'];

/** Line-item rows that are amounts of money. */
$itemAmounts = ['Unit price'];

/**
 * The modifier rows, printed as the list they are rather than one comma-joined sentence.
 *
 * Read from the line's own lists — each entry is one modifier exactly as the document named it — so
 * nothing is split on a comma that might belong inside a name.
 *
 * @var array<string, Closure(NormalizedItem): list<string>> $modifierLists
 */
$modifierLists = [
    'Options' => static fn(NormalizedItem $i): array => $i->options,
    'Additions' => static fn(NormalizedItem $i): array => $i->additions,
    'Combinations' => static fn(NormalizedItem $i): array => $i->combinations,
];

/** @param list<string> $entries */
$list = static function (array $entries): string {
    if ($entries === []) {
        return '<span class="util-muted">&mdash;</span>';
    }

    $out = '<ul class="ot-list">';

    foreach ($entries as $entry) {
        $out .= '<li class="ot-list__item">' . Html::encode($entry) . '</li>';
    }

    return $out . '</ul>';
};

/** The section headings as a reader expects them. The comparison's own titles stay its own. */
$sectionHeading = static fn(string $title): string => match ($title) {
    'Customer' => 'Customer details',
    'Order' => 'Order details',
    'Delivery address' => 'Delivery address',
    default => $title,
};

/**
 * A section's score, drawn beside its heading on the demo panel.
 *
 * Only on the demo panel, because the number is a statement about what the trainee entered — the same
 * reason the per-field verdicts are only on that side. Side by side the two panels share one row track
 * per element, so a heading that grows for the badge grows on both sides and the invoices stay level
 * (see the subgrid block in `demo-orders.css`); stacked, there is nothing to stay level with.
 *
 * The coverage line is not decoration. A reader must be able to count the rows below the heading and
 * arrive at this number, so the denominator says how many of the rows they can see were scored — and
 * `--thin` says so louder when the number rests on less than half of them.
 */
$sectionScore = static function (?SectionScore $section) use ($v1Shares): string {
    if ($section === null) {
        return '';
    }

    if (!$section->isScored()) {
        // Shown, never scored, and the reason differs: an informational section is never scored by
        // design, everything else here simply had nothing comparable in it.
        $why = $section->informationalOnly
            ? 'Shown for reference and not scored.'
            : 'Nothing in this section could be compared, so it is left out of the overall score.';

        return '<span class="ot-sscore ot-sscore--none" title="' . Html::encode($why) . '">'
            . '<span class="ot-sscore__value">' . ($section->informationalOnly ? 'Not scored' : 'N/A')
            . '</span></span>';
    }

    $percent = $section->displayPercent() ?? 0;
    $tone = $percent >= 90 ? 'good' : ($percent >= 70 ? 'fair' : 'poor');
    $unit = $section->scoredUnits === 1 ? $section->unit : $section->unit . 's';

    $share = $v1Shares === [] ? $section->weight : ($v1Shares[$section->title] ?? 0.0);
    $title = $share > 0
        ? 'Worth ' . number_format($share, 2) . '% of the overall score.'
        : 'Not counted towards the overall score.';

    return '<span class="ot-sscore ot-sscore--' . $tone . '" title="' . Html::encode($title) . '">'
        . '<span class="ot-sscore__value">' . $percent . '%</span>'
        . '<span class="ot-sscore__meta' . ($section->hasLowCoverage() ? ' ot-sscore__meta--thin' : '') . '">'
        . Html::encode($section->scoredUnits . ' of ' . $section->visibleUnits . ' ' . $unit) . '</span>'
        . '</span>';
};

/*
 * Section-wise percentages are not shown for now (owner request, 2026-12-10; ResultsController::SHOW_SECTION_SCORES):
 * the badges beside Customer details, Order details, Delivery address and Order items — including their "N/A",
 * "Not scored" and "2 of 3 fields" lines — and the per-section figures in the overall score's tooltip. Presentation
 * only: every section is still scored exactly as before, the overall match score is the same figure, nothing stored
 * changes, and the Serious mistakes list stays. The helpers above are kept as they were.
 */
if (!$showSectionScores) {
    $sectionScore = static fn(?SectionScore $section): string => '';
    $notInTraining = '';
}

/*
 * The overall figure's own explanation, built from what the sections already carry.
 *
 * The weighting is not restated here: each section brought its own weight, so there is exactly one
 * table of weights in the application and this is a reader of it. A section that could not be scored
 * is absent from the breakdown rather than shown as a zero, because that is how it was treated.
 */
$overallParts = [];

/*
 * A section that could not be scored leaves the denominator, so the ones that could share the whole in
 * their policy proportions. Those shares are what this order's figure was made of, and what the tooltip
 * and the explanation print — so the figures a reader multiplies out add up to the overall.
 */
$appliedWeight = 0.0;

foreach ($score->sections as $scored) {
    if ($scored->weight > 0 && $scored->percent !== null) {
        $appliedWeight += $scored->weight;
    }
}

/** @var list<string> $appliedNote this order's sections and their share of its overall */
$appliedNote = [];

foreach ($score->sections as $scored) {
    $scoredPercent = $scored->displayPercent();

    if ($scored->weight > 0 && $scoredPercent !== null && $appliedWeight > 0) {
        $share = number_format($scored->weight / $appliedWeight * 100, 2) . '%';
        $overallParts[] = $sectionHeading($scored->title) . ' ' . $scoredPercent . '% at ' . $share;
        $appliedNote[] = $sectionHeading($scored->title) . ' ' . $share;
    }
}

// Said only when it differs from the policy: when every section was scored, the shares are the policy.
$appliedDiffers = $score->isAvailable() && count($appliedNote) < count($score->weighting);

$overallTitle = $trainingScore === null
    ? ($score->unavailableReason ?? 'Nothing in this comparison could be scored.')
    : ($unified
        ? 'Unified score (v2) — the same figure Manage Orders and Practice Orders give this order' . ($showSectionScores ? ': ' . implode(', ', $overallParts) : '') . '.'
        : 'Earlier training score (v1): Order items and Order details only, weighted 90 : 40 (69.23% : 30.77% when both apply).');

/*
 * The weighting, in words, from the same place the arithmetic took it. A reader who wants to check the
 * figure needs the weights; restating them as prose would have been a second copy to keep in step.
 *
 * The whole table rather than this order's applicable part: it is the policy, and it is the same on
 * every comparison. What this particular order's figure was made of is on the card's own tooltip,
 * where a section that could not be scored is simply absent.
 */
$weightNote = [];

foreach ($score->weighting as $weighted => $share) {
    $weightNote[] = $sectionHeading($weighted) . ' ' . number_format($share, 2) . '%';
}

$weightTotal = number_format(array_sum($score->weighting), 2);

// The figure the results list shows for this attempt, to one decimal, as it shows it.
$overallPercent = $trainingScore === null ? null : rtrim(rtrim(number_format($trainingScore, 1), '0'), '.');
$overallTone = $trainingScore === null
    ? 'unknown'
    : ($trainingScore >= 90 ? 'good' : ($trainingScore >= 70 ? 'fair' : 'poor'));

/**
 * The line's own heading inside an invoice: what was ordered.
 *
 * The product code is not printed — here or as a row: it is the kitchen's routing code, not something
 * the trainee is checked on. It is still in the stored order, and lines are never paired on it.
 */
$itemTitle = static function (?NormalizedItem $item): string {
    if ($item === null) {
        return '<span class="util-muted">Not on this order</span>';
    }

    return Html::encode($item->name ?? 'Unnamed item');
};

/**
 * A row both documents left empty is not a row.
 *
 * Decided **here, once, from the shared comparison**, and handed to both panels — never as a condition
 * inside the markup. A side that dropped a row the other kept would slide everything below it out of
 * step, and the two orders would quietly disagree about which line is which.
 *
 * Empty means the document said nothing: `null`, empty, or whitespace. It does not mean zero. `0`,
 * `0.00` and a customer count of `1` are answers, and the comparison turns on them — so a stated zero
 * keeps its row, and only a genuine absence on *both* sides removes one.
 */
$isBlank = static fn(?string $v): bool => $v === null || trim($v) === '';

/** @var list<FieldComparison> $fields */
$keepFilled = static function (array $fields) use ($isBlank): array {
    $kept = [];

    foreach ($fields as $field) {
        /** @var FieldComparison $field */
        if ($isBlank($field->original) && $isBlank($field->demo)) {
            continue;
        }

        $kept[] = $field;
    }

    return $kept;
};

// Totals close an invoice, so the items go above them. Partitioned by title rather than by position:
// if the comparator ever reorders its sections, the worst case is that items fall last, not that a
// section silently disappears.
//
// A section left with no rows goes too, heading and all: that is what makes Delivery address vanish
// for a take-out order without this template knowing what take-out is.
/** @var list<array{title: string, fields: list<FieldComparison>}> $leadingSections */
$leadingSections = [];

/** @var list<array{title: string, fields: list<FieldComparison>}> $totalsSections */
$totalsSections = [];

foreach ($comparison->sections as $section) {
    /** @var ComparisonSection $section */
    // Customer count and Status are not shown — and, read from the same list, not scored.
    $fields = $keepFilled(ComparisonScorer::shownFields($section));

    if ($fields === []) {
        continue;
    }

    if ($section->title === 'Totals') {
        $totalsSections[] = ['title' => $section->title, 'fields' => $fields];

        continue;
    }

    $leadingSections[] = ['title' => $section->title, 'fields' => $fields];
}

/*
 * Payment details, decided once from BOTH orders and handed to both panels.
 *
 * The card, its expiry and its billing ZIP, compared — and scored with Order details, under whose
 * heading they print. A row exists when either order has something to print in it, so both invoices
 * put out the same rows and stay level; the side without a value prints a dash.
 *
 * The processing fee goes in Totals, where it is part of the total it explains; it appears when either
 * order was paid by card or was charged one.
 */
$paymentFields = $keepFilled($comparison->payment);
$showFeeRow = PaymentDisplay::showsFee($comparison->original, $comparison->demo);

/**
 * The same rule inside each line item, so an empty Options or Instructions row goes as well — and the
 * product code, which this page does not show, goes with them.
 *
 * @var array<int, list<FieldComparison>> $itemFields
 */
$itemFields = [];

foreach ($comparison->items as $index => $item) {
    /** @var ItemComparison $item */
    $shownItemFields = [];

    foreach ($item->fields as $field) {
        if (!in_array($field->label, ComparisonScorer::HIDDEN_ITEM_FIELDS, true)) {
            $shownItemFields[] = $field;
        }
    }

    $itemFields[$index] = $keepFilled($shownItemFields);
}

/**
 * One invoice.
 *
 * Called twice, once per side, and told which side it is. Everything it prints comes from that side
 * alone: `$side` picks the value, and only the demo panel is given the verdicts to show.
 */
$panel = static function (
    string $side,
    string $kind,
    int $orderId,
    ?NormalizedOrder $order,
) use (
    $comparison,
    $trainingSections,
    $notInTraining,
    $referenceOnly,
    $countedExtra,
    $leadingSections,
    $totalsSections,
    $itemFields,
    $value,
    $verdict,
    $itemTitle,
    $score,
    $sectionScore,
    $sectionHeading,
    $notScored,
    $referenceItemFields,
    $itemAmounts,
    $amount,
    $modifierLists,
    $list,
    $paymentFields,
    $showFeeRow,
): string {
    $isDemo = $side === 'demo';
    $pick = static fn(FieldComparison $f): ?string => $isDemo ? $f->demo : $f->original;
    $mark = static fn(FieldComparison|ItemComparison $c): string => !$isDemo ? ''
        : ($c instanceof FieldComparison && isset($referenceOnly[$c->label])
            ? '<span class="ot-mark ot-mark--note">' . Html::encode($referenceOnly[$c->label]) . '</span>'
            : ($c instanceof FieldComparison && $countedExtra($c)
                ? '<span class="ot-mark ot-mark--extra">Not on the original (counted)</span>'
                : $verdict($c)));

    // A row with nothing to say beside its value prints no verdict slot, so its value sits where the
    // same value sits on the original panel — the totals in particular end flush with each other.
    $line = static function (string $label, string $rendered, string $markup, string $extra = '') use ($isDemo): string {
        return '<div class="ot-book__line' . $extra . '">'
            . '<dt class="ot-book__term">' . Html::encode($label) . '</dt>'
            . '<dd class="ot-book__desc">' . $rendered
            . ($isDemo && $markup !== '' ? '<span class="ot-book__mark">' . $markup . '</span>' : '')
            . '</dd></div>';
    };

    // A demo row that disagrees is tinted as well as labelled, so a reader scanning the column finds the
    // few rows that matter without reading every value.
    $tint = static fn(FieldComparison $f): string => $isDemo && $f->status !== ComparisonStatus::Match && !isset($referenceOnly[$f->label])
        ? ' ot-book__line--' . $f->status->modifier()
        : '';

    $out = '<section class="ot-book ot-book--' . Html::encode($side) . '" aria-label="' . Html::encode($kind) . '">';

    // The name only when the document has one: a placeholder dash under the heading told the reader
    // nothing. The phone is not shown on this page, here or as a row.
    $name = $order?->customer->displayName();

    $out .= '<header class="ot-book__head">'
        . '<span class="ot-book__kind">' . Html::encode($kind) . '</span>'
        . '<span class="ot-book__number">#' . Html::encode((string) $orderId) . '</span>'
        . ($name === null || trim($name) === '' ? '' : '<span class="ot-book__who">' . Html::encode($name) . '</span>')
        . '</header>';

    foreach ($leadingSections as $section) {
        $out .= '<div class="ot-book__section"><h3 class="ot-book__section-title">'
            . Html::encode($sectionHeading($section['title']))
            . ($isDemo ? (in_array($section['title'], $trainingSections, true) ? $sectionScore($score->section($section['title'])) : $notInTraining) : '')
            . '</h3><dl class="ot-book__lines">';

        // The payment method is one of the Order section's scored fields. It is printed under its own
        // heading with the card details below, and all of them share the one Order details score.
        $payment = null;

        foreach ($section['fields'] as $field) {
            if ($section['title'] === 'Order' && $field->label === 'Payment method') {
                $payment = $field;

                continue;
            }

            $out .= $line($field->label, $value($pick($field)), $mark($field), $tint($field));
        }

        if ($section['title'] === 'Order' && ($payment !== null || $paymentFields !== [])) {
            $out .= '</dl><h4 class="ot-book__subhead">Payment details</h4><dl class="ot-book__lines">';

            if ($payment !== null) {
                $out .= $line($payment->label, $value($pick($payment)), $mark($payment), $tint($payment));
            }

            // Card, expiry, billing ZIP — each with its verdict. A detail only one order kept reads
            // "Not available" and is not counted; see `OrderComparator::payment()`.
            foreach ($paymentFields as $field) {
                $shown = $pick($field);
                $out .= $line(
                    $field->label,
                    $shown === NormalizedOrder::CARD_NOT_RECORDED
                        ? '<span class="util-muted">' . Html::encode($shown) . '</span>'
                        : $value($shown),
                    $mark($field),
                    $tint($field),
                );
            }
        }

        $out .= '</dl></div>';
    }

    // ---- the lines themselves -------------------------------------------------------------------
    $out .= '<div class="ot-book__section ot-book__section--items"><h3 class="ot-book__section-title">'
        . 'Order items'
        . ($isDemo ? $sectionScore($score->section('Order items')) : '')
        . '</h3>';

    if ($comparison->items === []) {
        $out .= '<p class="util-muted">'
            . ($comparison->itemsWereCompared() ? 'No line items on this order.' : 'No line items to show.')
            . '</p>';
    } else {
        $out .= '<div class="ot-items">';

        foreach ($comparison->items as $index => $item) {
            /** @var ItemComparison $item */
            $mine = $isDemo ? $item->demo : $item->original;

            // A product on one side only is one finding, and its heading says so once: "Missing from
            // demo" or "Extra product in demo". Its rows carry the line's tint and no label of their
            // own — repeating the verdict on each of them read as one charge per row, and the score
            // charges the line exactly once.
            $lineVerdict = ComparisonScorer::itemVerdict($item);
            $oneSided = $lineVerdict === ComparisonStatus::MissingInDemo
                || $lineVerdict === ComparisonStatus::ExtraInDemo;
            $lineTint = $isDemo && $oneSided ? ' ot-book__line--' . $lineVerdict->modifier() : '';

            $out .= '<article class="ot-book__item' . ($mine === null ? ' ot-book__item--absent' : '') . '">'
                . '<header class="ot-book__item-head">'
                . '<h4 class="ot-book__item-name">' . $itemTitle($mine) . '</h4>'
                . ($isDemo ? '<span class="ot-book__mark">' . $verdict($item) . '</span>' : '')
                . '</header><dl class="ot-book__lines">';

            foreach ($itemFields[$index] ?? [] as $field) {
                /** @var FieldComparison $field */
                $rendered = match (true) {
                    isset($modifierLists[$field->label]) => $mine === null
                        ? $value(null)
                        : $list($modifierLists[$field->label]($mine)),
                    in_array($field->label, $itemAmounts, true) => $amount($pick($field)),
                    default => $value($pick($field)),
                };

                // Shown, never scored: no verdict. Every demo price and options list says so — matching
                // or not — so the note reads as a property of the row rather than as a finding about it.
                // A line the demo does not have prints a dash and no note.
                if (in_array($field->label, $referenceItemFields, true)) {
                    $shown = $pick($field);

                    $out .= $line(
                        $field->label,
                        $rendered,
                        $isDemo && $shown !== null && trim($shown) !== '' ? $notScored : '',
                        $lineTint,
                    );

                    continue;
                }

                $out .= $oneSided
                    ? $line($field->label, $rendered, '', $lineTint)
                    : $line($field->label, $rendered, $mark($field), $tint($field));
            }

            $out .= '</dl></article>';
        }

        $out .= '</div>';
    }

    // Lines the provider marked removed belong to the original invoice and are not expected opposite.
    //
    // The demo panel still emits its own block rather than nothing. Both invoices must put out the same
    // number of rows in the same order for the shared row grid to pair them up, and a side that quietly
    // skipped a row would slide its totals one line out of step with the other's. So the counterpart is
    // a real, labelled statement of why this side has no such lines — not a spacer.
    if ($comparison->removedItems !== []) {
        $out .= '<div class="ot-book__removed"><h4 class="ot-book__item-name">'
            . ($isDemo ? 'Removed lines' : 'Removed from the original order') . '</h4>';

        if ($isDemo) {
            $out .= '<p class="util-muted">The provider removed these lines from the original order, so '
                . 'they are not expected here and nothing is missing.</p></div>';
        } else {
            $out .= '<p class="util-muted">The provider marked these lines removed. They are not expected '
                . 'in the demo order and are not compared.</p><ul class="ot-removed-items">';

            foreach ($comparison->removedItems as $removed) {
                $out .= '<li>' . Html::encode($removed->name ?? 'Unnamed item')
                    . ($removed->quantityLabel() !== null ? ' &times;' . Html::encode($removed->quantityLabel()) : '')
                    . '</li>';
            }

            $out .= '</ul></div>';
        }
    }

    $out .= '</div>';

    // ---- totals close the invoice ----------------------------------------------------------------
    //
    // For reference only: no score, no verdicts, no tint. Each side prints its own amounts as stored,
    // and nothing about them counts towards the overall.
    foreach ($totalsSections as $section) {
        $out .= '<div class="ot-book__section ot-book__section--totals">'
            . '<h3 class="ot-book__section-title">' . Html::encode($section['title']) . '</h3>'
            . '<dl class="ot-book__lines">';

        $last = array_key_last($section['fields']);

        foreach ($section['fields'] as $key => $field) {
            // The card processing fee is already inside the total, so it is printed just above it —
            // then the lines above the total add up to it.
            if ($key === $last && $showFeeRow) {
                $out .= $line('Card processing fee', $amount($order?->totals->processingFee), '');
            }

            // The grand total is the figure anybody actually looks for, so it is set apart rather than
            // left as the last of seven identical rows.
            $out .= $line(
                $field->label,
                $amount($pick($field)),
                '',
                $key === $last ? ' ot-book__line--grand' : '',
            );
        }

        $out .= '</dl></div>';
    }

    return $out . '</section>';
};
?>

<?php
/*
 * The same wrapper the branch above uses, and that every other Training page uses.
 *
 * `data-aot` is not decoration: the Testing Results dialog loads this page in an iframe and shows it only once it
 * finds `[data-aot]` in the frame's document (see `assets/ai-training/training.js`). Without it a COMPLETED result
 * — the only kind worth opening — answered 200 and still fell back to "could not be shown in this window", while
 * the incomplete branch above, which has the marker, displayed correctly.
 *
 * The `aot` class matters too: `.aot [hidden]` and `.aot .page-header__actions` in `training.css` are scoped to it,
 * so without the wrapper this page also lost those rules.
 */
?>
<div class="aot" data-aot>

    <div class="page-header">
        <div>
            <?php if ($ownPanel): ?>
            <h1 class="page-header__title">Your training result</h1>
            <p class="page-header__subtitle"><?= Html::encode($storeName) ?> &middot; Order #<?= Html::encode((string) $attempt->sourceOrderId) ?></p>
            <?php else: ?>
            <h1 class="page-header__title">Order Comparison</h1>
            <p class="page-header__subtitle">
                <?= Html::encode($storeName) ?> &middot; Store #<?= Html::encode((string) $sourceId) ?>
                &mdash; what the AI customer ordered, beside what the trainee entered in Order58.
            </p>
            <?php endif; ?>
        </div>
    </div>

    <?php
    // A row of its own, rather than the shared header's action slot.
    //
    // `.page-header` lays its title and its actions out with `space-between` and lets them wrap. This
    // page's subtitle is a sentence, so the row always wrapped — and a wrapped row has no second item to
    // be spaced against, which left the controls huddled at one end with the width unused. Worse, where
    // they ended up depended on how long the subtitle happened to be.
    //
    // So the controls get their own full-width row: the three actions at the left, the score at the right,
    // and nothing about the heading above can move either of them.
    ?>
    <div class="ot-toolbar">
        <div class="ot-toolbar__actions">
            <?php
            /*
         * "Sync Original Order Items" is gone (Stage 7a).
         *
         * It posted to the per-order items endpoint, which no longer exists: an order's lines now
         * arrive inside the order from the Case Order response, so there is nothing for a per-order
         * control to fetch. The availability notice above still says when the left-hand panel has no
         * items — see `ItemAvailability` — and the remedy is a Case Order synchronisation, which
         * covers every order the provider returns in one request.
         */
            ?>
            <?php
            // `btn` alone draws no box — the base class is layout and typography, and a variant supplies
            // the surface. Without one this sat in a row of buttons as bare link text. `btn--secondary` is
            // the same variant View Receipt uses, so the three controls now read as one set.
            //
            // The visible label is shortened and the accessible name keeps the whole sentence, which still
            // contains it — a screen reader is told which call, and the toolbar does not grow to say so.
            ?>
            <a class="btn btn--secondary" href="<?= Html::encode($resultsUrl) ?>"
                aria-label="All training attempts on this order">
                <span aria-hidden="true">📋</span> All Attempts
            </a>
            <a class="btn btn--secondary" href="<?= Html::encode($receiptUrl) ?>">
                <span aria-hidden="true">🧾</span> View Receipt
            </a>
            <?php if ($ownPanel): ?>
            <a class="btn btn--primary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">Back to training orders</a>
            <?php endif; ?>
        </div>

        <?php
        // Not an action, so it is not in the action group: nothing here is pressed. It is the one figure
        // the page exists to produce, captioned with its scope — this demo order against this original,
        // and nothing wider. An uncaptioned percentage on a page about a trainee's work becomes a figure
        // about the trainee.
        //
        // Unavailable prints as unavailable rather than as 0%. The reason is already on this page — the
        // mirror notice above, or the item-synchronisation alert below — so it is not repeated here.
        ?>
        <div class="ot-score ot-score--<?= Html::encode($overallTone) ?>"
            title="<?= Html::encode($overallTitle) ?>">
            <span class="ot-score__label">Overall match score</span>
            <?php // `!== null` rather than `isAvailable()`: the same question, but it narrows the type.
            ?>
            <span class="ot-score__value<?= $overallPercent === null ? ' ot-score__value--unavailable' : '' ?>">
                <?= $overallPercent === null
                    ? 'Not scored'
                    : Html::encode($overallPercent . '%') ?>
            </span>
            <span class="ot-score__scope">
                <?= $trainingScore !== null ? 'training score' : 'see the note below' ?>
            </span>
            <?= UnifiedScoringExplained::summary($score) ?>
        </div>
    </div>

    <?php if ($findings !== null): ?>
        <?= $this->render(__DIR__ . '/panel/_findings', ['findings' => $findings]) ?>
    <?php endif; ?>

    <?php if ($ownPanel): ?>
    <dl class="tr-facts">
        <div><dt>Practiced</dt><dd><?= Html::encode($attempt->createdAt->format('M j, Y g:i A')) ?> UTC</dd></div>
        <div><dt>Call time</dt><dd><?= Html::encode($callLabel) ?></dd></div>
        <div><dt>Your order</dt><dd>#<?= Html::encode((string) $demo->demoOrderId) ?></dd></div>
        <div><dt>AI customer</dt><dd data-aot-result-provider title="<?= Html::encodeAttribute($aiCustomer . ($aiTiming === '' ? '' : ' · ' . $aiTiming)) ?>"><?= Html::encode(TrainingAttempt::providerLabel($attempt->aiProvider)) ?></dd></div>
    </dl>
    <?php else: ?>
    <div class="card">
        <dl class="ot-summary">
            <div>
                <dt>Store</dt>
                <dd><?= Html::encode($storeName) ?> &middot; Store #<?= Html::encode((string) $sourceId) ?></dd>
            </div>
            <div>
                <dt>Original order</dt>
                <dd>#<?= Html::encode((string) $demo->sourceOrderId) ?></dd>
            </div>
            <div>
                <dt>Demo order</dt>
                <dd>#<?= Html::encode((string) $demo->demoOrderId) ?></dd>
            </div>
            <div>
                <dt>Trainee</dt>
                <dd><?= Html::encode($roleLabel) ?> <?= Html::encode($attempt->actorName !== '' ? $attempt->actorName : ('#' . $attempt->actorId)) ?></dd>
            </div>
            <div>
                <dt>Trained</dt>
                <dd><?= Html::encode($attempt->createdAt->format('M j, Y g:i A')) ?> UTC<?= $attempt->callSeconds === null ? '' : ' &middot; call ' . Html::encode($callLabel) ?></dd>
            </div>
            <div>
                <dt>AI customer</dt>
                <dd data-aot-result-provider><?= Html::encode($aiCustomer) ?><?= $aiTiming === '' ? '' : ' &middot; ' . Html::encode($aiTiming) ?></dd>
            </div>
        </dl>
    </div>
    <?php endif; ?>

    <?php if (!$comparison->hasOriginal()): ?>
        <div class="notice notice--warning">
            <strong>The expected order could not be read.</strong>
            The order stored with this training attempt for #<?= Html::encode((string) $demo->sourceOrderId) ?>
            is empty, so there is nothing to compare against. Everything the trainee entered is shown on the right.
        </div>
    <?php endif; ?>

    <?php if ($comparison->itemNote() !== ''): ?>
        <?php
        // Why the line items below read as they do. Two different kinds of message share this one place:
        // "these cannot be compared" and "these are from an earlier fetch". Both are statements about the
        // synchronisation, and neither is a statement about the trainee — which is exactly what the old
        // behaviour got wrong when it reported every demo line as invented.
        ?>
        <div class="alert alert--<?= Html::encode($comparison->itemAvailability->modifier()) ?>" role="status">
            <?= Html::encode($comparison->itemNote()) ?>
            <?php if ($comparison->itemsSyncedAt !== null && $comparison->itemAvailability->isStale()): ?>
                Last synchronized <?= Html::encode($comparison->itemsSyncedAt) ?>.
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="ot-books">
        <?= $panel('original', $ownPanel ? 'What the customer ordered' : 'Original order', $demo->sourceOrderId, $comparison->original) ?>
        <?= $panel('demo', $ownPanel ? 'What you entered' : 'Demo / test order', $demo->demoOrderId, $comparison->demo) ?>
    </div>

    <?php
    // How the figures above were arrived at, in the same place as the figures.
    //
    // Not a nicety: the score is only defensible if a reader can count the rows on this page and reach the
    // same number. So every rule that moves it is stated — including the two that make a row count for
    // nothing and the one that makes a row count for nothing at all — and the weights are printed from the
    // same table the arithmetic used rather than retyped here.
    ?>
    <details class="ot-books__note">
        <summary>How this score is calculated</summary>
        <?php if ($unified): ?>
            <?= UnifiedScoringExplained::details($score) ?>
        <?php else: ?>
            <p class="util-muted">
                Each scored section counts the rows shown in it: a row that agrees counts in full, one that differs
                or is missing from the demo counts as nothing. A field both orders left empty is not shown and not
                counted &mdash; silence is not agreement. A value only the demo order has is shown as
                &ldquo;Missing in original&rdquo; but is not counted against it, because the original frequently
                holds no name, state or email to compare. A row marked &ldquo;Not available&rdquo; could not be
                compared and is not counted either.
            </p>
            <p class="util-muted">
                <strong>In AI Order Training only Order details and Order items count.</strong> The customer&rsquo;s
                name, phone and address are made up by the AI customer, so Customer details and Delivery address are
                shown for reference and marked &ldquo;Not scored&rdquo;. The section rules below are the
                same ones Manage Orders uses.
            </p>
            <p class="util-muted">
                <strong>Customer details</strong> score the customer fields shown; the phone number and the customer
                count are not shown or scored, and when nothing else is recorded the section is not shown and
                leaves the overall. <strong>Order details</strong> score the order type and the payment details together, as
                one score: payment method, card (last four digits), expiration date and billing ZIP. A card detail
                counts only when both orders recorded it &mdash; when only one did, the other was either not paid
                by card, which the payment method already counts, or its card details were not kept. The order
                status is not shown or scored. <strong>Delivery address</strong> scores city, state, postal code and
                street 2; the original order&rsquo;s street line is never stored, so the street is compared through
                Destination, the full address line, which counts once. A take-out order has no address to score,
                and the section then leaves the overall rather than counting as zero.
            </p>
            <p class="util-muted">
                <strong>Order items</strong> count one unit for every product line on either order. A product is
                only ever paired with the same product. A product &ldquo;Missing from demo&rdquo;, or an
                &ldquo;Extra product in demo&rdquo;, counts as one unit worth nothing &mdash; once, not once per
                row, so a single line is charged a single time &mdash; and an extra product means the section
                cannot reach 100%. A wrong product entered in place of an ordered one is both: the ordered product
                is missing and the wrong one is extra. Within a matched product, the product, additions,
                combinations and instructions count once each and the quantity counts double, and a difference
                in any of them marks the product &ldquo;Different&rdquo;. Options, which repeats Additions and
                Combinations, and the unit price, which follows the menu, are shown marked &ldquo;Not
                scored&rdquo;. <strong>Totals</strong> are shown for reference and are not scored.
            </p>
            <p class="util-muted">
                The overall is the <strong>training score</strong>: the Order items and Order details sections, weighted
                90&nbsp;:&nbsp;40 &mdash; the relative weights Manage Orders gives those two sections &mdash; and printed to
                one decimal place, as on the training results list. A section that could not be scored leaves the
                average. It is this Practice Order measured against the order the AI customer placed, and nothing wider.
                This result was scored before the unified scoring went live and keeps that method.
            </p>
        <?php endif; ?>
    </details>

    <?= $recordingSection() ?>
    <?= $transcript() ?>
</div>