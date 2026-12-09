<?php

declare(strict_types=1);

use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Html\Html;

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
 */

$assetManager->register(AdminAsset::class);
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

<body class="aot-embedded">
    <?php $this->beginBody() ?>
    <div class="content">
        <?= $content ?>
    </div>
    <?php $this->endBody() ?>
</body>

</html>
<?php $this->endPage();
