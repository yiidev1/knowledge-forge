<?php

declare(strict_types=1);

use App\Agent\Application\CurrentAgent;
use App\Agent\Web\Layout\TrainingPanelAsset;
use App\Auth\Application\CurrentImpersonation;
use App\Shared\Web\Flash\FlashMessages;
use App\Shared\Web\Support\AlphabetIndex;
use App\UserManagement\Web\UserManagementAsset;
use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Html\Html;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Yii\View\Renderer\Csrf;

/**
 * @var \App\Shared\ApplicationParams $applicationParams
 * @var Aliases $aliases
 * @var Yiisoft\Assets\AssetManager $assetManager
 * @var string $content
 * @var Yiisoft\View\WebView $this
 * @var CurrentRoute $currentRoute
 * @var UrlGeneratorInterface $urlGenerator
 * @var CurrentAgent $currentAgent
 * @var FlashMessages $flash
 * @var Csrf $csrf
 * @var CurrentImpersonation $impersonation
 */

$assetManager->register(AdminAsset::class);
// While an administrator is logged in as this user, every page carries the banner (and its styles).
$impersonating = $impersonation->isActive();
if ($impersonating) {
    $assetManager->register(UserManagementAsset::class);
}

$agent = $currentAgent->getOrNull();
$activeRoute = $currentRoute->getName() ?? '';

// The shared training pages: the main column only, so an agent's own sidebar is the same here as on every other
// page. A trainee's sidebar has its own look, on all of their pages.
$isTrainee = TrainingPanelAsset::isTrainee($agent);
$isTraining = TrainingPanelAsset::appliesTo($agent, $activeRoute);
if ($isTraining) {
    $assetManager->register(TrainingPanelAsset::class);
}
$this->addCssFiles($assetManager->getCssFiles());
$this->addCssStrings($assetManager->getCssStrings());
$this->addJsFiles($assetManager->getJsFiles());

// The active A–Z letter for the Stores sidebar (from the ?letter= query on the agent store list). Derived
// here rather than in the sidebar so the partial stays a pure renderer, matching the admin layout.
$activeLetter = AlphabetIndex::ALL;
$currentUri = $currentRoute->getUri();
if ($currentUri !== null) {
    parse_str($currentUri->getQuery(), $queryParams);
    $letterParam = $queryParams['letter'] ?? null;
    $activeLetter = AlphabetIndex::normalize(is_string($letterParam) ? $letterParam : null);
}

/** @var list<array{level: string, message: string}> $flashMessages */
$flashMessages = $flash->consume();

$this->beginPage();
?>
<!DOCTYPE html>
<html lang="<?= Html::encode($applicationParams->locale) ?>">

<head>
    <meta charset="<?= Html::encode($applicationParams->charset) ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="<?= Html::encode($aliases->get('@baseUrl/favicon.svg')) ?>" type="image/svg+xml">
    <title><?= Html::encode($this->getTitle()) ?></title>
    <?php $this->head() ?>
</head>

<body>
    <?php $this->beginBody() ?>
    <div class="app<?= $isTrainee ? ' app--trainee' : '' ?>">
        <?= $this->render(__DIR__ . '/_sidebar', [
            'activeRoute' => $activeRoute,
            'activeLetter' => $activeLetter,
            'agent' => $agent,
            'urlGenerator' => $urlGenerator,
            'csrf' => $csrf,
        ]) ?>

        <div class="main<?= $isTraining ? ' tr-panel' : '' ?>">
            <?php if ($impersonating): ?>
                <?= $this->render($aliases->get('@src') . '/Web/Shared/Layout/Admin/_impersonation', ['impersonation' => $impersonation, 'urlGenerator' => $urlGenerator, 'csrf' => $csrf]) ?>
            <?php endif; ?>
            <div class="content">
                <?= $this->render($aliases->get('@src') . '/Web/Shared/Layout/Admin/_flash', ['messages' => $flashMessages]) ?>
                <?= $content ?>
            </div>
        </div>
    </div>
    <?php $this->endBody() ?>
</body>

</html>
<?php $this->endPage();
