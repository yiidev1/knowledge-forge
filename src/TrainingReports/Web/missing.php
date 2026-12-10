<?php

declare(strict_types=1);

use Yiisoft\Html\Html;

/**
 * @var Yiisoft\View\WebView $this
 * @var string $message
 */

$this->setTitle('Not found — AI Training Reports');
$this->setParameter('breadcrumbs', [['label' => 'AI Training Reports', 'route' => 'training-reports.overview'], ['label' => 'Not found']]);
?>
<div class="card" data-trp-missing>
    <h1 class="page-header__title">Not found</h1>
    <p><?= Html::encode($message) ?></p>
</div>
