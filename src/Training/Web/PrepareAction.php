<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Shared\Application\Time\AppTimeZone;
use App\Training\Application\PracticeReadiness;
use App\Training\Domain\OrderSource;
use App\Training\Domain\TrainingOrderReaderInterface;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use Yiisoft\Router\HydratorAttribute\RouteArgument;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

/**
 * Start Training: the preparation page for one order (GET .../order/{source}/{sourceId}/{orderId}).
 *
 * Shows what a trainee needs before opening the Practice Order — store, order number, type, date and
 * whether it is ready — and deliberately not the order's items or the customer's details. Opening this
 * page writes nothing; the attempt is started only by Open Practice Order.
 */
readonly class PrepareAction
{
    public function __construct(
        private WebViewRenderer $viewRenderer,
        private TrainingOrderReaderInterface $orders,
        private AppTimeZone $timeZone,
    ) {}

    public function __invoke(
        #[RouteArgument]
        string $source,
        #[RouteArgument]
        int $sourceId,
        #[RouteArgument]
        int $orderId,
    ): ResponseInterface {
        $surface = $this->surface();
        $orderSource = OrderSource::ofOrder($source);
        $order = $orderSource === null ? null : $this->orders->find($orderSource, $sourceId, $orderId, $surface->agentScope);

        if ($order === null) {
            return $this->viewRenderer
                ->withLayout($surface->layout)
                ->render(__DIR__ . '/missing', ['surface' => $surface])
                ->withStatus(404);
        }

        return $this->viewRenderer
            ->withLayout($surface->layout)
            ->render(__DIR__ . '/prepare', [
                'surface' => $surface,
                'order' => $order,
                'link' => PracticeReadiness::of($order),
                'date' => $this->formatDate($order->createdAt, $order->timezone),
            ]);
    }

    protected function surface(): TrainingSurface
    {
        return TrainingSurface::staff();
    }

    private function formatDate(?int $createdAt, ?string $timezone): string
    {
        if ($createdAt === null) {
            return '—';
        }

        $zone = $this->timeZone->zone();

        if ($timezone !== null && $timezone !== '') {
            try {
                $zone = new DateTimeZone($timezone);
            } catch (Throwable) {
            }
        }

        return (new DateTimeImmutable('@' . $createdAt))->setTimezone($zone)->format('M j, Y g:i A T');
    }
}
