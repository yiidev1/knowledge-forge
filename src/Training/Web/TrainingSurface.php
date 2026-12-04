<?php

declare(strict_types=1);

namespace App\Training\Web;

/**
 * Which panel a request is in, and what that panel may do here.
 *
 * Administrators and operation users share one set of routes behind the Order Testing gate; agents have
 * their own, behind the agent and practice gates. The gates decide who reaches a route — this only says
 * which routes, which layout and which store scope belong together, so the two sets cannot drift apart.
 */
final readonly class TrainingSurface
{
    private function __construct(
        public string $indexRoute,
        public string $orderRoute,
        public string $practiceRoute,
        public string $layout,
        /** Narrow every read to the stores an agent may practise on. */
        public bool $agentScope,
        /** Offer the three Sync buttons and their endpoints. */
        public bool $canSync,
    ) {}

    public static function staff(): self
    {
        return new self(
            'ai-training',
            'ai-training.order',
            'ai-training.order.practice',
            '@src/Web/Shared/Layout/Admin/layout.php',
            agentScope: false,
            canSync: true,
        );
    }

    public static function agent(): self
    {
        return new self(
            'agent.ai-training',
            'agent.ai-training.order',
            'agent.ai-training.order.practice',
            '@src/Agent/Web/Layout/layout.php',
            agentScope: true,
            canSync: false,
        );
    }
}
