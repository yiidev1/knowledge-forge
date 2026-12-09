<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Practice\Web\PracticeAsset;
use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Assets\AssetBundle;

/**
 * The AI Order Training page's script and styles.
 *
 * Depends on the Practice asset for two existing controls rather than a copy of them: the searchable
 * store picker (`data-practice-store`) and the native dialog openers (`data-practice-dialog-open`). A file
 * rather than an inline script, because the content-security policy is `script-src 'self'`.
 */
final class TrainingAsset extends AssetBundle
{
    public ?string $basePath = '@assets/ai-training';
    public ?string $baseUrl = '@assetsUrl/ai-training';
    public ?string $sourcePath = '@assetsSource/ai-training';

    public array $depends = [AdminAsset::class, PracticeAsset::class];
    public array $css = ['training.css'];
    public array $js = ['training.js', 'voice.js', 'session.js', 'call-panel.js'];
}
