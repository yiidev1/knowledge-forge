<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Shared\Domain\Clock\ClockInterface;
use App\Training\Application\OriginalOrderSyncRunner;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Router\HydratorAttribute\RouteArgument;
use Yiisoft\Session\SessionInterface;

use function ignore_user_abort;
use function set_time_limit;

/**
 * POST /ai-training/sync/{jobId}/run — the whole synchronisation, in this request.
 *
 * Only a job that has not started is run (the claim is conditional), so a second call, a second tab or
 * a joined press changes nothing and simply answers the job as it stands. Before any Order58 request:
 *  - the session is closed, so the dialog's progress polls — and every other page — are not held
 *    behind this request's session lock;
 *  - a closed tab or a proxy timeout cannot stop it half-way: it carries on to the end, and its result
 *    is on the job row either way, which is what the dialog reads.
 */
final readonly class SyncRunAction
{
    public function __construct(
        private OriginalOrderSyncRunner $runner,
        private SessionInterface $session,
        private ClockInterface $clock,
        private JsonResponder $json,
    ) {}

    public function __invoke(
        #[RouteArgument]
        int $jobId,
    ): ResponseInterface {
        $this->session->close();
        ignore_user_abort(true);
        // Waiting on the network is not counted by PHP's limit on Linux; this covers the CPU side of a
        // very large week (mapping and hashing) without ever being why a sync stops half-way.
        set_time_limit(600);

        $job = $this->runner->run($jobId);

        return $job === null
            ? $this->json->json(404, ['error' => 'No such synchronisation.'])
            : $this->json->json(200, ['job' => $job->toArray($this->clock->now())]);
    }
}
