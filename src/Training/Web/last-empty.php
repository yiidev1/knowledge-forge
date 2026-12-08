<?php

declare(strict_types=1);

use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * "Last Order Result" before the reader has completed any training.
 *
 * @var Yiisoft\View\WebView $this
 * @var UrlGeneratorInterface $urlGenerator
 * @var TrainingSurface $surface
 */

$this->setTitle('Last Order Result');
$this->setParameter('breadcrumbs', [['label' => 'Last Order Result']]);
?>
<div class="page-header">
    <div>
        <h1 class="page-header__title">Last Order Result</h1>
    </div>
</div>
<section class="card aot-last-empty" data-aot-last-empty>
    <p class="aot-last-empty__text">No completed training results yet.</p>
    <p class="util-muted">Complete an AI Order Training — talk to the customer and submit the Practice Order — and your result will appear here.</p>
    <p><a class="btn btn--primary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">Go to AI Order Training</a></p>
</section>
