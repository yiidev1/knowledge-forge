<?php

declare(strict_types=1);

use App\Training\Domain\OrderTypeLabel;
use App\Training\Domain\Readiness;
use App\Training\Domain\TrainingOrder;
use App\Training\Web\TrainingAsset;
use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * Start Training — preparation for one order. Deliberately without the order's items or the customer's
 * details: those are for the AI customer of the next phase, not for the trainee to read.
 *
 * @var Yiisoft\View\WebView $this
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var UrlGeneratorInterface $urlGenerator
 * @var Yiisoft\Yii\View\Renderer\Csrf $csrf
 * @var TrainingSurface $surface
 * @var TrainingOrder $order
 * @var Readiness $link
 * @var string $date
 */

$assetManager->register(TrainingAsset::class);

$indexUrl = $urlGenerator->generate($surface->indexRoute);
$this->setTitle('Start Training — order #' . $order->sourceOrderId);
$this->setParameter('breadcrumbs', [
    ['label' => 'AI Order Training', 'route' => $surface->indexRoute],
    ['label' => 'Order #' . $order->sourceOrderId],
]);

$practiceUrl = $urlGenerator->generate($surface->practiceRoute, [
    'source' => $order->source->value,
    'sourceId' => $order->accountId,
    'orderId' => $order->sourceOrderId,
]);
$details = match ($order->itemsStatus) {
    'SYNCED', 'EMPTY' => ['Complete', 'badge--success'],
    'PENDING' => ['Still synchronising', 'badge--warning'],
    'FAILED' => ['Could not be fetched', 'badge--error'],
    default => ['Included with the Case Order', 'badge--muted'],
};
?>
<div class="aot" data-aot>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Start Training</h1>
        <p class="page-header__subtitle">Get ready, then open the Practice Order to take this order as the restaurant.</p>
    </div>
    <div class="page-header__actions">
        <a class="btn btn--secondary" href="<?= Html::encodeAttribute($indexUrl) ?>">Back to AI Order Training</a>
    </div>
</div>

<section class="card aot-prepare">
    <dl class="aot-prepare__facts">
        <div><dt>Store</dt><dd><?= Html::encode($order->storeName !== '' ? $order->storeName : 'Store #' . $order->accountId) ?></dd></div>
        <div><dt>Order number</dt><dd class="util-mono">#<?= Html::encode((string) $order->sourceOrderId) ?></dd></div>
        <div><dt>Order type</dt><dd><?= Html::encode(OrderTypeLabel::label($order->type)) ?></dd></div>
        <div><dt>Order date</dt><dd><?= Html::encode($date) ?></dd></div>
        <div>
            <dt>Source</dt>
            <dd><?= Html::encode($order->inOriginal && $order->inCase ? 'Original Order (also a Case Order)' : ($order->inOriginal ? 'Original Order' : 'Case Order')) ?></dd>
        </div>
        <div>
            <dt>Practice readiness</dt>
            <dd>
                <?php if ($link->isReady()): ?>
                    <span class="badge badge--success">Ready</span>
                <?php else: ?>
                    <span class="badge badge--error">Not Ready</span>
                    <span class="aot-reason"><?= Html::encode($link->reason) ?></span>
                <?php endif; ?>
            </dd>
        </div>
        <div>
            <dt>Order details</dt>
            <dd><span class="badge <?= $details[1] ?>"><?= Html::encode($details[0]) ?></span></dd>
        </div>
    </dl>

    <?php if ($link->isReady()): ?>
        <form method="post" action="<?= Html::encodeAttribute($practiceUrl) ?>" target="_blank" rel="noopener noreferrer"
              class="aot-prepare__actions" data-aot-practice>
            <?= $csrf->hiddenInput() ?>
            <button class="btn btn--primary" type="submit" data-aot-practice-open>Open Practice Order</button>
            <span class="aot-reason">Opens the Order58 Practice Order page in a new tab.</span>
        </form>
        <p class="alert alert--error" data-aot-practice-error role="alert" hidden></p>
        <p class="alert alert--warning" data-aot-practice-blocked role="status" hidden>
            Your browser blocked the new tab.
            <a href="" target="_blank" rel="noopener noreferrer" data-aot-practice-link>Open the Practice Order</a>.
        </p>
    <?php else: ?>
        <p class="alert alert--warning">
            This order cannot open a Practice Order yet: <?= Html::encode($link->reason) ?>.
        </p>
    <?php endif; ?>
</section>
</div>
