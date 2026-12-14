<?php

declare(strict_types=1);

namespace App\Agent\Web\Layout;

use App\Agent\Domain\AgentIdentity;
use App\Agent\Domain\Order58Role;
use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Assets\AssetBundle;

/**
 * The look and the small page helpers of the training pages an agent and a trainee share.
 *
 * Registered by the agent layout after the page's own assets, only where {@see self::appliesTo()} says so: no
 * administrator or operation page and no other Agent Panel page ever loads it. The floating AI Customer window copies
 * the opening page's stylesheets, so it wears the same file.
 */
final class TrainingPanelAsset extends AssetBundle
{
    public ?string $basePath = '@assets/training-panel';
    public ?string $baseUrl = '@assetsUrl/training-panel';
    public ?string $sourcePath = '@assetsSource/training-panel';

    public array $depends = [AdminAsset::class];
    public array $css = ['training-panel.css'];
    public array $js = ['training-panel.js'];

    /** AI Order Training and Testing Results (every `agent.ai-training…` page) — a trainee's whole application. */
    public static function appliesTo(?AgentIdentity $agent, string $route): bool
    {
        return $agent !== null && (str_starts_with($route, 'agent.ai-training') || self::isTrainee($agent));
    }

    public static function isTrainee(?AgentIdentity $agent): bool
    {
        return $agent !== null && Order58Role::fromUserType($agent->userType) === Order58Role::Trainee;
    }
}
