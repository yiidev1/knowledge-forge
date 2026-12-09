<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\OrderTesting\Domain\TestActorInterface;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Web\Flash\FlashMessages;
use App\Shared\Web\Support\FormData;
use App\Shared\Web\Support\Redirect;
use App\Training\Application\Voice\VoiceProviders;
use App\Training\Infrastructure\DbTrainingPreferenceRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

use function sprintf;
use function str_starts_with;

/**
 * Setting AI Tool (POST …/ai-training/settings): the signed-in person's AI voice provider for their NEXT
 * trainings. Mounted on the staff and the agent listing, behind the same access as the listing itself; each
 * person saves only their own choice (the same actor identity their attempts carry), so trainees can compare
 * providers without affecting one another.
 *
 * A future attempt, not a running one: attempts already started keep the provider they were created with.
 * An unknown value or a provider that is not configured on this server is refused — nothing is saved and no
 * other provider is chosen instead.
 */
final readonly class ProviderSettingsAction
{
    public function __construct(
        private CurrentRoute $currentRoute,
        private TestActorInterface $testActor,
        private VoiceProviders $providers,
        private DbTrainingPreferenceRepository $preferences,
        private ClockInterface $clock,
        private FlashMessages $flash,
        private Redirect $redirect,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $back = str_starts_with((string) $this->currentRoute->getName(), 'agent.') ? TrainingSurface::agent()->indexRoute : TrainingSurface::staff()->indexRoute;
        $provider = $this->providers->get(FormData::fromRequest($request)->string('ai_provider'));

        if ($provider === null) {
            $this->flash->error('That is not an AI provider this server knows about. Nothing was changed.');

            return $this->redirect->afterPost($back);
        }

        if (!$provider->isConfigured()) {
            $this->flash->error(sprintf('%s is not configured on this server yet, so it cannot be selected. %s Nothing was changed.', $provider->label(), (string) $provider->problem()));

            return $this->redirect->afterPost($back);
        }

        $this->preferences->save($this->testActor->initiatorType()->value, $this->testActor->initiatorId(), $provider->id(), $this->clock->now());
        $this->flash->success(sprintf(
            'AI provider saved: %s (%s). Your new trainings will use it; trainings already started keep their own provider.',
            $provider->label(),
            $provider->model(),
        ));

        return $this->redirect->afterPost($back);
    }
}
