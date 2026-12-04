<?php

declare(strict_types=1);

namespace App\Training\Web;

final readonly class AgentPracticeOrderAction extends PracticeOrderAction
{
    protected function surface(): TrainingSurface
    {
        return TrainingSurface::agent();
    }
}
