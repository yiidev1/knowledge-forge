<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Assets\AssetBundle;

/**
 * AI Training Reports' stylesheet (layout of the cards, the tables and the SVG charts' colours). No script: the
 * filters are an ordinary GET form and the charts are server-rendered SVG.
 */
final class TrainingReportsAsset extends AssetBundle
{
    public ?string $basePath = '@assets/training-reports';
    public ?string $baseUrl = '@assetsUrl/training-reports';
    public ?string $sourcePath = '@assetsSource/training-reports';

    public array $depends = [AdminAsset::class];
    public array $css = ['reports.css'];
}
