<?php

declare(strict_types=1);

use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * An order that does not exist, or that this reader may not see — the same answer for both.
 *
 * @var Yiisoft\View\WebView $this
 * @var UrlGeneratorInterface $urlGenerator
 * @var TrainingSurface $surface
 */

$this->setTitle('Order not available');
?>
<section class="card">
    <h1 class="page-header__title">That order is not available</h1>
    <p>It may not have been synchronised yet, or it belongs to a store you cannot practise on.</p>
    <p><a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">Back to AI Order Training</a></p>
</section>
