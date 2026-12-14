<?php

declare(strict_types=1);

use App\Agent\Domain\AgentIdentity;
use App\Agent\Domain\Order58Role;
use Yiisoft\Html\Html;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Yii\View\Renderer\Csrf;

/**
 * @var string $activeRoute
 * @var AgentIdentity|null $agent
 * @var UrlGeneratorInterface $urlGenerator
 * @var Csrf $csrf
 * @var Yiisoft\View\WebView $this
 */

// The agent realm is intentionally small. Kept as a list so it reads like the admin sidebar and can grow if
// the agent gains more pages.
//
// `match` is a prefix list; `except` narrows it. Rule list lives *under* the rule-chat route namespace
// (`agent.rule-chat.sources.rules`), so without the exception it would light up Rule Chat as well as itself.
// Excluding the namespace rather than enumerating every rule-chat route keeps a future rule-chat route
// highlighting correctly without another edit here.
$items = [
    ['label' => 'Store Chat', 'icon' => '🏬', 'route' => 'agent.home', 'match' => ['agent.home', 'agent.chat.']],
    [
        'label' => 'Rule Chat',
        'icon' => '📜',
        'route' => 'agent.rule-chat.index',
        'match' => ['agent.rule-chat.'],
        'except' => ['agent.rule-chat.sources.'],
    ],
    [
        'label' => 'Rule list',
        'icon' => '📋',
        'route' => 'agent.rule-chat.sources.rules',
        'match' => ['agent.rule-chat.sources.'],
    ],
    [
        'label' => 'Practice Orders',
        'icon' => '🎧',
        'route' => 'agent.practice-orders',
        'match' => ['agent.practice-orders'],
    ],
    [
        'label' => 'AI Order Training',
        'icon' => '🤖',
        'route' => 'agent.ai-training',
        'match' => ['agent.ai-training'],
        'except' => ['agent.ai-training.testing-results', 'agent.ai-training.last-result'],
    ],
    // The reader's own completed training results (grouped by order, View Details in a dialog), right below.
    // The old Last Order Result address still answers and lights this entry.
    [
        'label' => 'Testing Results',
        'icon' => '🧾',
        'route' => 'agent.ai-training.testing-results',
        'match' => ['agent.ai-training.testing-results', 'agent.ai-training.last-result'],
    ],
];

// A trainee's whole application is AI Order Training (and their Testing Results), so those are the only entries they see. Presentation
// only: every other address here is refused to them server-side (RequireAgentMiddleware and the practice
// gate send them back to AI Order Training), whether or not it is linked.
$role = $agent !== null ? Order58Role::fromUserType($agent->userType) : null;
$isTrainee = $role === Order58Role::Trainee;

if ($isTrainee) {
    $items = array_values(array_filter($items, static fn(array $item): bool => in_array($item['route'], ['agent.ai-training', 'agent.ai-training.testing-results'], true)));
    // The same two entries, named for the person training and drawn with line icons (24x24 strokes).
    foreach ($items as $i => $item) {
        $results = $item['route'] === 'agent.ai-training.testing-results';
        $items[$i]['label'] = $results ? 'My Training Results' : $item['label'];
        $items[$i]['paths'] = $results
            ? ['M3 3v18h18', 'M7 15l4-5 3 3 5-7']
            : ['M4 13v-1a8 8 0 0 1 16 0v1', 'M4 14a2 2 0 0 1 2-2h1v7H6a2 2 0 0 1-2-2z', 'M20 14a2 2 0 0 0-2-2h-1v7h1a2 2 0 0 0 2-2z', 'M18 19a3 3 0 0 1-3 2h-2'];
    }
}

$navItems = [];
foreach ($items as $item) {
    try {
        $href = $urlGenerator->generate($item['route']);
    } catch (Throwable) {
        continue;
    }

    $active = false;
    foreach ($item['match'] as $prefix) {
        if ($activeRoute === $prefix || str_starts_with($activeRoute, $prefix)) {
            $active = true;
            break;
        }
    }

    foreach ($item['except'] ?? [] as $prefix) {
        if (str_starts_with($activeRoute, $prefix)) {
            $active = false;
            break;
        }
    }

    $navItems[] = ['label' => $item['label'], 'icon' => $item['icon'], 'paths' => $item['paths'] ?? [], 'href' => $href, 'active' => $active];
}

$agentName = $agent?->displayName;
$logoutUrl = $agent !== null ? $urlGenerator->generate('agent.logout') : null;
$csrfInput = $agent !== null ? (string) $csrf->hiddenInput() : '';
?>
<aside class="sidebar">
    <div class="sidebar__brand">
        <span class="sidebar__brand-mark">KF</span>
        <span><?= $isTrainee ? 'Trainee Panel' : 'Agent Panel' ?></span>
    </div>

    <div class="sidebar__section"><?= $isTrainee ? 'Training' : 'Chat' ?></div>
    <nav class="sidebar__nav">
        <?php foreach ($navItems as $navItem): ?>
            <a
                class="sidebar__link<?= $navItem['active'] ? ' sidebar__link--active' : '' ?>"
                href="<?= Html::encode($navItem['href']) ?>"<?= $isTrainee && $navItem['active'] ? ' aria-current="page"' : '' ?>>
                <?php if ($navItem['paths'] === []): ?>
                <span class="sidebar__link-icon" aria-hidden="true"><?= Html::encode($navItem['icon']) ?></span>
                <?php else: ?>
                <svg class="sidebar__link-icon" viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?php foreach ($navItem['paths'] as $d): ?><path d="<?= Html::encodeAttribute($d) ?>"/><?php endforeach; ?></svg>
                <?php endif; ?>
                <span><?= Html::encode($navItem['label']) ?></span>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar__spacer"></div>

    <?php if ($agentName !== null && $logoutUrl !== null): ?>
        <div class="sidebar__user">
            <?php if ($isTrainee): ?><span class="tr-avatar" aria-hidden="true"><?= Html::encode(mb_strtoupper(mb_substr(trim($agentName), 0, 1))) ?></span><?php endif; ?>
            <div class="sidebar__user-name"><?= Html::encode($agentName) ?></div>
            <div class="sidebar__user-role"><?= $isTrainee ? 'Trainee' : 'Agent' ?></div>
            <form class="sidebar__logout" method="post" action="<?= Html::encode($logoutUrl) ?>">
                <?= $csrfInput ?>
                <button type="submit" class="btn btn--secondary btn--sm btn--block">Sign out</button>
            </form>
        </div>
    <?php endif; ?>
</aside>