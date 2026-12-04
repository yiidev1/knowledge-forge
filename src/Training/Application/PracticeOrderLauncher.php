<?php

declare(strict_types=1);

namespace App\Training\Application;

use App\OrderTesting\Application\TestAttemptService;
use App\OrderTesting\Domain\TestActorInterface;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingOrderReaderInterface;

/**
 * Open Practice Order: the link, and the attempt that lets the resulting demo order be credited.
 *
 * ## The existing attempt tracking, unchanged
 *
 * An attempt is keyed on the store and Order58's order number — the same number the demo order's file is
 * named after, whichever API the order was synchronised through. So starting one here is exactly what the
 * Practice Order button on Manage Orders does, and a demo order made from this tab is credited the same
 * way. Nothing is written by opening the preparation page; only this press starts an attempt.
 */
final readonly class PracticeOrderLauncher
{
    public function __construct(
        private TrainingOrderReaderInterface $orders,
        private TestAttemptService $attempts,
        private TestActorInterface $actor,
    ) {}

    /** @return array{url: string|null, error: string|null, status: int} */
    public function launch(OrderSource $source, int $accountId, int $sourceOrderId, bool $agentScope): array
    {
        $order = $this->orders->find($source, $accountId, $sourceOrderId, $agentScope);

        if ($order === null) {
            return ['url' => null, 'error' => 'That order is not available to you.', 'status' => 404];
        }

        $link = PracticeReadiness::of($order);

        if (!$link->isReady() || $link->url === null) {
            return ['url' => null, 'error' => 'Not ready for a Practice Order: ' . $link->reason . '.', 'status' => 422];
        }

        $outcome = $this->attempts->start($accountId, $sourceOrderId, $this->actor->initiatorType(), $this->actor->initiatorId());

        if (!$outcome->isAllowed()) {
            return ['url' => null, 'error' => (string) $outcome->refusal, 'status' => 409];
        }

        return ['url' => $link->url, 'error' => null, 'status' => 200];
    }
}
