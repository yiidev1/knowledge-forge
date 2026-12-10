<?php

declare(strict_types=1);

namespace App\TrainingReports\Web;

/**
 * Which AI Training Reports pages and filters are offered.
 *
 * The scope filters — "Who is included" (role), "Login as User attempts" and "Order source" — are hidden too (owner,
 * 2026-12-10): while hidden, every report uses their defaults whatever an old link says — agents and trainees only (no
 * administrators' or operation users' own attempts), Login as User attempts left out, every order source — and a
 * person's report exists only for agents and trainees. Their implementation stays; pass `scopeFilters: true` to offer
 * them again.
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
        public bool $scopeFilters = false,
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
