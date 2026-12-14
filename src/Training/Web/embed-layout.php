<?php

declare(strict_types=1);

use App\Agent\Application\CurrentAgent;
use App\Agent\Web\Layout\TrainingPanelAsset;
use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Html\Html;
use Yiisoft\Router\CurrentRoute;

/**
 * The layout of a training result shown INSIDE the Testing Results dialog (`?embed=1`): the page's own content and
 * stylesheets, without the panel's sidebar around it. Links leave the dialog for the whole tab (`base target`), so
 * nothing ever opens a page-inside-a-page.
 *
 * @var \App\Shared\ApplicationParams $applicationParams
 * @var Yiisoft\Aliases\Aliases $aliases
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var string $content
 * @var Yiisoft\View\WebView $this
 * @var CurrentAgent $currentAgent
 * @var CurrentRoute $currentRoute
 */

$assetManager->register(AdminAsset::class);
// An agent's or a trainee's result looks the same inside the dialog as on its own page.
$isTraining = TrainingPanelAsset::appliesTo($currentAgent->getOrNull(), $currentRoute->getName() ?? '');
if ($isTraining) {
    $assetManager->register(TrainingPanelAsset::class);
}
$this->addCssFiles($assetManager->getCssFiles());
$this->addCssStrings($assetManager->getCssStrings());
$this->addJsFiles($assetManager->getJsFiles());

$this->beginPage();
?>
<!DOCTYPE html>
<html lang="<?= Html::encode($applicationParams->locale) ?>">

<head>
    <meta charset="<?= Html::encode($applicationParams->charset) ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <base target="_top">
    <title><?= Html::encode($this->getTitle()) ?></title>
    <?php $this->head() ?>
</head>

<body class="aot-embedded<?= $isTraining ? ' tr-panel' : '' ?>">
    <?php $this->beginBody() ?>
    <div class="content">
        <?= $content ?>
    </div>
    <?php $this->endBody() ?>
</body>

</html>
<?php $this->endPage();
