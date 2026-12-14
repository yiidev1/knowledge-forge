<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\OrderTesting\Domain\InitiatorType;
use App\OrderTesting\Domain\TestActorInterface;

/**
 * The training pages of a person who trains: the Agent Panel and the Trainee Panel (an administrator logged in as
 * either reads them the same way — the effective identity). Both panels share one set of templates (`panel/`), one
 * stylesheet and one script; administrators and operation users keep the staff pages. Presentation only: nobody's
 * access, data or actions depend on it.
 */
final class TrainingPanel
{
    public static function applies(TrainingSurface $surface, TestActorInterface $actor): bool
    {
        return $surface->agentScope && in_array($actor->initiatorType(), [InitiatorType::Agent, InitiatorType::Trainee], true);
    }

    /** The results page is called what the reader's own menu calls it. */
    public static function resultsTitle(TestActorInterface $actor): string
    {
        return $actor->initiatorType() === InitiatorType::Trainee ? 'My Training Results' : 'Testing Results';
    }
}
