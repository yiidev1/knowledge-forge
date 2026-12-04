<?php

declare(strict_types=1);

namespace App\Training\Web;

/** The agent panel's AI Order Training: its eligible stores only, and no synchronisation. */
final readonly class AgentIndexAction extends IndexAction
{
    protected function surface(): TrainingSurface
    {
        return TrainingSurface::agent();
    }
}
