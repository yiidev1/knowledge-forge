<?php

declare(strict_types=1);

use App\TrainingReports\Domain\PerformanceBands;
use App\TrainingReports\Web\ReportVisibility;
use Yiisoft\Definitions\DynamicReference;

/**
 * AI Training Reports (read-only). The reader, the controller and the CSV export are autowired; the performance
 * bands come from configuration (`AI_TRAINING_REPORT_BANDS`, `AI_TRAINING_REPORT_MIN_COMPLETED`), and which pages are
 * offered from here.
 *
 * @var array $params
 */

$reports = $params['app/ai-training-reports'];

return [
    PerformanceBands::class => DynamicReference::to(static fn(): PerformanceBands => PerformanceBands::fromConfig(
        (string) $reports['bands'],
        (int) $reports['minCompleted'],
    )),

    // Mistake Analysis and AI Provider Performance are hidden for now (owner, 2026-12-10). Set either to true to
    // offer it again — its tab, links and address come back; its code was never removed.
    ReportVisibility::class => DynamicReference::to(static fn(): ReportVisibility => new ReportVisibility(
        mistakeAnalysis: false,
        providerPerformance: false,
    )),
];
