<?php

declare(strict_types=1);

namespace App\Training\Web;

/**
 * Which mount of AI Order Training a request came through: the staff one (administrators and operation
 * users) or the agent one. Route names, layout, store scope and whether sync is offered follow from it.
 */
final readonly class TrainingSurface
{
    private function __construct(
        public string $indexRoute,
        public string $orderRoute,
        public string $practiceRoute,
        public string $trainRoute,
        public string $sessionRoute,
        public string $resultsRoute,
        public string $resultRoute,
        /** The attempt's receipt comparison, inside this module. */
        public string $receiptRoute,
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
            'ai-training.order.train',
            'ai-training.session',
            'ai-training.results',
            'ai-training.result',
            'ai-training.result.receipt',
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
            'agent.ai-training.order.train',
            'agent.ai-training.session',
            'agent.ai-training.results',
            'agent.ai-training.result',
            'agent.ai-training.result.receipt',
            '@src/Agent/Web/Layout/layout.php',
            agentScope: true,
            canSync: false,
        );
    }
}
