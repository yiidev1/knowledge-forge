<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

/**
 * Which AI Training Reports pages are offered.
 *
 * Mistake Analysis and AI Provider Performance are kept — their queries, templates, exports and tests stay in the
 * code base — but hidden for now (owner's decision, 2026-12-10): no tab, no link, no drill-down, no order-difference
 * filter, and their addresses answer 404 like a page that does not exist. To offer one again, pass `true` for it in
 * `config/common/di/training-reports.php`; nothing else needs to change.
 */
final readonly class ReportVisibility
{
    public function __construct(
        public bool $mistakeAnalysis = false,
        public bool $providerPerformance = false,
    ) {}

    /** @return array<string, array{0: string, 1: string}> the tabs to show, in order: key => [label, route name] */
    public function tabs(): array
    {
        $tabs = [];

        foreach (ReportViews::TABS as $key => $tab) {
            if (($key === 'mistakes' && !$this->mistakeAnalysis) || ($key === 'providers' && !$this->providerPerformance)) {
                continue;
            }
            $tabs[$key] = $tab;
        }

        return $tabs;
    }
}
