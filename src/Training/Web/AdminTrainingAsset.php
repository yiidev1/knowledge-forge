<?php

declare(strict_types=1);

namespace App\Training\Web;

use Yiisoft\Assets\AssetBundle;

/**
 * The compact layout of the administrators' order list and attempts list. Operation users read the same templates and
 * never load this file; every rule in it starts at `.aot-admin`, which only an administrator's page has.
 */
final class AdminTrainingAsset extends AssetBundle
{
    public ?string $basePath = '@assets/ai-training-admin';
    public ?string $baseUrl = '@assetsUrl/ai-training-admin';
    public ?string $sourcePath = '@assetsSource/ai-training-admin';

    public array $depends = [TrainingAsset::class];
    public array $css = ['training-admin.css'];
}
