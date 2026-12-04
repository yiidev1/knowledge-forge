<?php

declare(strict_types=1);

use App\OrderTesting\Domain\Comparison\ComparisonStatus;
use App\OrderTesting\Domain\Comparison\NormalizedItem;
use App\OrderTesting\Domain\Comparison\OrderComparison;
use App\Training\Domain\TrainingAttempt;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * One attempt's result: the score, the expected order beside the order the trainee entered, and the
 * conversation. The expected receipt is shown only for a completed attempt.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var UrlGeneratorInterface $urlGenerator
 * @var TrainingSurface $surface
 * @var TrainingAttempt $attempt
 * @var string $storeName
 * @var OrderComparison|null $comparison
 * @var array{score: ?float, full: App\OrderTesting\Domain\Comparison\ComparisonScore}|null $score
 */

$assetManager->register(TrainingAsset::class);
$this->setTitle('Training result — order #' . $attempt->sourceOrderId);
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Order Training', 'route' => $surface->indexRoute],
    ['label' => 'Result — order #' . $attempt->sourceOrderId],
]);
$resultsUrl = $urlGenerator->generate($surface->resultsRoute, ['source' => $attempt->source->value, 'sourceId' => $attempt->accountId, 'orderId' => $attempt->sourceOrderId]);
$item = static function (?NormalizedItem $i): string {
    if ($i === null) {
        return '<span class="aot-receipt__opts">—</span>';
    }
    $opts = array_values(array_filter($i->options, static fn(string $o): bool => $o !== ''));

    return '<div class="aot-receipt__name">' . Html::encode(($i->quantity ?? 1) . ' × ' . ($i->productName ?? $i->name ?? 'Item')) . '</div>'
        . ($opts !== [] ? '<div class="aot-receipt__opts">' . Html::encode(implode(', ', $opts)) . '</div>' : '')
        . ($i->instructions !== null && $i->instructions !== '' ? '<div class="aot-receipt__opts">Note: ' . Html::encode($i->instructions) . '</div>' : '');
};
$mark = static fn(ComparisonStatus $s): string => match ($s) {
    ComparisonStatus::Match => '<span class="badge badge--success aot-mark">Correct</span>',
    ComparisonStatus::Different => '<span class="badge badge--warning aot-mark">Different</span>',
    ComparisonStatus::MissingInDemo => '<span class="badge badge--error aot-mark">Missing</span>',
    ComparisonStatus::ExtraInDemo => '<span class="badge badge--error aot-mark">Extra</span>',
    default => '<span class="badge badge--muted aot-mark">Not compared</span>',
};
$counts = ['ok' => 0, 'diff' => 0, 'missing' => 0, 'extra' => 0];
foreach ($comparison?->items ?? [] as $row) {
    match ($row->status) {
        ComparisonStatus::Match => $counts['ok']++,
        ComparisonStatus::Different => $counts['diff']++,
        ComparisonStatus::MissingInDemo => $counts['missing']++,
        ComparisonStatus::ExtraInDemo => $counts['extra']++,
        default => null,
    };
}
?>
<div class="aot" data-aot>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Training result</h1>
        <p class="page-header__subtitle"><?= Html::encode($storeName) ?> · Order #<?= Html::encode((string) $attempt->sourceOrderId) ?> · <?= Html::encode($attempt->actorName) ?></p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($resultsUrl) ?>">All attempts</a>
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">AI Order Training</a>
    </div>
</div>

<?php if ($comparison === null || $score === null): ?>
    <div class="card"><p class="aot-empty">
        <?= $attempt->status === 'AWAITING' ? 'Awaiting Practice Order — the submitted order has not been matched yet. Open the training and press Finish Training again.' : 'This training has not been completed yet, so there is no result to show.' ?>
    </p></div>
<?php else: ?>
    <div class="card aot-score">
        <span class="aot-score__value"><?= $score['score'] === null ? '—' : Html::encode(rtrim(rtrim(number_format($score['score'], 1), '0'), '.')) . '%' ?></span>
        <div>
            <div class="aot-strong"><?= $score['score'] === null ? 'Not scored' : ($score['score'] >= 95 ? 'Excellent' : ($score['score'] >= 80 ? 'Pass' : 'Needs practice')) ?></div>
            <div class="aot-reason"><?= $counts['ok'] ?> correct · <?= $counts['diff'] ?> different · <?= $counts['missing'] ?> missing · <?= $counts['extra'] ?> extra. Customer name, phone and address are made up for training and are not scored.</div>
        </div>
    </div>
    <div class="aot-receipts">
        <section class="aot-receipt">
            <h3>Expected order</h3>
            <?php foreach ($comparison->items as $row): ?>
                <?php if ($row->original !== null): ?><div class="aot-receipt__item"><?= $item($row->original) ?></div><?php endif; ?>
            <?php endforeach; ?>
        </section>
        <section class="aot-receipt">
            <h3>Your Practice Order</h3>
            <?php foreach ($comparison->items as $row): ?>
                <div class="aot-receipt__item"><?= $row->demo === null ? '<span class="aot-receipt__opts">Not entered</span>' : $item($row->demo) ?><?= $mark($row->status) ?></div>
            <?php endforeach; ?>
        </section>
    </div>
<?php endif; ?>

<?php if ($attempt->transcript !== []): ?>
    <details class="card aot-transcript-card">
        <summary class="aot-strong">Conversation</summary>
        <ol class="aot-call__transcript aot-call__transcript--review">
            <?php foreach ($attempt->transcript as $l): ?>
                <?php if (!is_array($l)) { continue; } $who = ($l['role'] ?? '') === 'customer' ? 'customer' : 'agent'; ?>
                <li class="aot-msg aot-msg--<?= $who ?>"><div class="aot-msg__bubble"><span class="aot-msg__who"><?= $who === 'customer' ? 'Customer' : Html::encode($attempt->actorName !== '' ? $attempt->actorName : 'Trainee') ?></span><span class="aot-msg__text"><?= Html::encode((string) ($l['text'] ?? '')) ?></span></div></li>
            <?php endforeach; ?>
        </ol>
    </details>
<?php endif; ?>
</div>
