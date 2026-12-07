<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\OrderTesting\Domain\TestActorInterface;
use App\OrderTesting\Infrastructure\DbDemoOrderRepository;
use App\Shared\Web\Actor\PracticeStoreScope;
use App\Training\Application\AttemptOwnership;
use App\Training\Application\Session\TrainingScorer;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingAttempt;
use App\Training\Domain\TrainingOrderReaderInterface;
use App\Training\Infrastructure\DbTrainingAttemptRepository;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function is_array;
use function str_starts_with;

/**
 * Training results: every attempt on one order, and one attempt's receipt comparison.
 *
 * Administrators and operation users see every attempt; an agent or trainee sees only their own (the same
 * Order58 account, in either role — see AttemptOwnership) — enforced in the
 * query and again on the single-attempt page, never by hiding links. The expected receipt is shown only
 * for a COMPLETED attempt, so an attempt in progress cannot be used to read the answer.
 */
final readonly class ResultsController
{
    public function __construct(
        private WebViewRenderer $viewRenderer,
        private CurrentRoute $currentRoute,
        private TestActorInterface $testActor,
        private PracticeStoreScope $scope,
        private TrainingOrderReaderInterface $orders,
        private DbTrainingAttemptRepository $attempts,
        private TrainingScorer $scorer,
        private ConnectionInterface $connection,
    ) {}

    /** GET …/order/{source}/{sourceId}/{orderId}/results */
    public function list(): ResponseInterface
    {
        $surface = $this->surface();
        $source = OrderSource::ofOrder((string) $this->currentRoute->getArgument('source'));
        $accountId = (int) $this->currentRoute->getArgument('sourceId');
        $orderId = (int) $this->currentRoute->getArgument('orderId');
        $order = $source === null ? null : $this->orders->find($source, $accountId, $orderId, $surface->agentScope);

        if ($order === null || $source === null) {
            return $this->render('missing', [], 404);
        }

        $mine = $surface->agentScope;
        $attempts = $this->attempts->forOrder(
            $source->value,
            $accountId,
            $orderId,
            $mine ? AttemptOwnership::typesFor($this->testActor->initiatorType()) : null,
            $mine ? $this->testActor->initiatorId() : null,
        );

        return $this->render('results', ['order' => $order, 'attempts' => $attempts]);
    }

    /** GET …/attempt/{attemptId}/result */
    public function detail(): ResponseInterface
    {
        $attempt = $this->visible();

        if ($attempt === null) {
            return $this->render('missing', [], 404);
        }

        $order = $this->orders->find($attempt->source, $attempt->accountId, $attempt->sourceOrderId, false);
        $comparison = null;
        $score = null;

        if ($attempt->status === 'COMPLETED' && $attempt->demoOrderId !== null) {
            $row = (new Query($this->connection))->from('{{%order_testing_demo_orders}}')->where(['id' => $attempt->demoOrderId])->one();

            if (is_array($row)) {
                $comparison = $this->scorer->comparison($attempt, DbDemoOrderRepository::fromRow($row));
                $score = $this->scorer->score($comparison);
            }
        }

        return $this->render('result', [
            'attempt' => $attempt,
            'storeName' => $order?->storeName ?? ('Store #' . $attempt->accountId),
            'comparison' => $comparison,
            'score' => $score,
        ]);
    }

    private function visible(): ?TrainingAttempt
    {
        $id = (string) $this->currentRoute->getArgument('attemptId');
        $attempt = $id === '' ? null : $this->attempts->find($id);

        if ($attempt === null) {
            return null;
        }

        if ($this->surface()->agentScope) {
            $own = AttemptOwnership::owns($this->testActor->initiatorType(), $this->testActor->initiatorId(), $attempt->actorType, $attempt->actorId);

            return $own && $this->scope->admitsStore($attempt->accountId) ? $attempt : null;
        }

        return $attempt;
    }

    /** @param array<string, mixed> $data */
    private function render(string $view, array $data, int $status = 200): ResponseInterface
    {
        $surface = $this->surface();

        return $this->viewRenderer
            ->withLayout($surface->layout)
            ->render(__DIR__ . '/' . $view, $data + ['surface' => $surface])
            ->withStatus($status);
    }

    private function surface(): TrainingSurface
    {
        return str_starts_with((string) $this->currentRoute->getName(), 'agent.') ? TrainingSurface::agent() : TrainingSurface::staff();
    }
}
