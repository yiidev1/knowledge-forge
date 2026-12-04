<?php

declare(strict_types=1);

namespace App\Training\Web;

final readonly class AgentPrepareAction extends PrepareAction
{
    protected function surface(): TrainingSurface
    {
        return TrainingSurface::agent();
    }
}
