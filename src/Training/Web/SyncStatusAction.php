<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Shared\Domain\Clock\ClockInterface;
use App\Training\Domain\SyncJobRepositoryInterface;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Router\HydratorAttribute\RouteArgument;

/**
 * A sync's progress, read-only (GET /ai-training/sync/{jobId}): what the dialog polls while the sync
 * request runs. Counts only, never order contents.
 *
 * A sync whose heartbeat stopped — its request died — is closed as interrupted here, so the dialog ends
 * on an honest message rather than polling forever.
 */
final readonly class SyncStatusAction
{
    public function __construct(
        private SyncJobRepositoryInterface $jobs,
        private ClockInterface $clock,
        private JsonResponder $json,
    ) {}

    public function __invoke(
        #[RouteArgument]
        int $jobId,
    ): ResponseInterface {
        $now = $this->clock->now();
        $this->jobs->closeInterrupted($now);
        $job = $this->jobs->find($jobId);

        return $job === null
            ? $this->json->json(404, ['error' => 'No such synchronisation.'])
            : $this->json->json(200, ['job' => $job->toArray($now)]);
    }
}
