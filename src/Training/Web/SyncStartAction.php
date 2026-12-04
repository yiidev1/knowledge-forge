<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Web\Support\FormData;
use App\Training\Application\OriginalOrderSyncService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Sync Orders (POST /ai-training/sync): validate, and record the sync — or join the one already running
 * for this store. Answers at once with the job's id; the dialog then asks {@see SyncRunAction} to run it
 * and polls {@see SyncStatusAction} for progress meanwhile.
 */
final readonly class SyncStartAction
{
    public function __construct(
        private OriginalOrderSyncService $service,
        private ClockInterface $clock,
        private JsonResponder $json,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $form = FormData::fromRequest($request);
        $result = $this->service->request($form->string('store'), $form->string('date_from'), $form->string('date_to'));

        if (!$result->isAccepted() || $result->job === null) {
            return $this->json->json(422, ['errors' => $result->errors]);
        }

        return $this->json->json(200, ['joined' => $result->joined, 'job' => $result->job->toArray($this->clock->now())]);
    }
}
