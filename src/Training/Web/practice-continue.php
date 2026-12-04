<?php

declare(strict_types=1);

use App\Training\Web\TrainingSurface;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * What Open Practice Order answers without script: the link to follow, or why there is none.
 *
 * @var Yiisoft\View\WebView $this
 * @var UrlGeneratorInterface $urlGenerator
 * @var TrainingSurface $surface
 * @var array{url: string|null, error: string|null, status: int} $result
 */

$this->setTitle('Open Practice Order');
?>
<section class="card">
    <?php if ($result['url'] !== null): ?>
        <h1 class="page-header__title">Practice Order is ready</h1>
        <p><a class="btn btn--primary" href="<?= Html::encodeAttribute($result['url']) ?>" rel="noopener noreferrer">Continue to the Practice Order</a></p>
    <?php else: ?>
        <h1 class="page-header__title">The Practice Order could not be opened</h1>
        <p class="alert alert--error"><?= Html::encode((string) $result['error']) ?></p>
        <p><a class="btn btn--secondary" href="<?= Html::encodeAttribute($urlGenerator->generate($surface->indexRoute)) ?>">Back to AI Order Training</a></p>
    <?php endif; ?>
</section>
