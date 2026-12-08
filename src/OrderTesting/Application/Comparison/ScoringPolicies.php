<?php

declare(strict_types=1);

namespace App\OrderTesting\Application\Comparison;

use App\OrderTesting\Domain\DemoOrder;
use DateTimeImmutable;
use DateTimeZone;
use Throwable;

/**
 * Which scoring policy applies to one submitted order: the unified version 2 for orders submitted at or
 * after `ORDER_SCORING_V2_SINCE`, version 1 for everything before — so a result already shown to someone
 * never changes when the rules change. Empty setting = version 2 is not live yet (everything stays v1). An
 * order without a submission time also keeps version 1: it cannot be proved to be new.
 *
 * The same rule for every module: Manage Orders, Practice Orders and AI Order Training ask this one
 * question about the same submitted order and get the same answer — and therefore the same score.
 */
final readonly class ScoringPolicies
{
    private ?int $since;

    /** @param string $v2Since a UTC date-time ("2026-12-08 12:00:00"), or '' when version 2 is not live */
    public function __construct(string $v2Since = '')
    {
        $since = null;

        if (trim($v2Since) !== '') {
            try {
                $since = (new DateTimeImmutable(trim($v2Since), new DateTimeZone('UTC')))->getTimestamp();
            } catch (Throwable) {
                $since = null; // an unreadable setting never rescores history
            }
        }

        $this->since = $since;
    }

    public function forDemo(DemoOrder $demo): ScoringPolicy
    {
        return $this->forSubmittedAt($demo->orderCreatedAt);
    }

    /** @param int|null $submittedAt when the order was submitted in Order58 (unix seconds) */
    public function forSubmittedAt(?int $submittedAt): ScoringPolicy
    {
        // Not live, or no submission time to compare: the earlier method — history is never rescored on a guess.
        if ($this->since === null || $submittedAt === null) {
            return ScoringPolicy::v1();
        }

        return $submittedAt >= $this->since ? ScoringPolicy::v2() : ScoringPolicy::v1();
    }

    public function isUnifiedLive(): bool
    {
        return $this->since !== null;
    }
}
