<?php

declare(strict_types=1);

namespace App\Training\Web;

use App\Training\Application\PracticeOrderLauncher;
use App\Training\Domain\OrderSource;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\HydratorAttribute\RouteArgument;
use Yiisoft\Yii\View\Renderer\WebViewRenderer;

use function str_contains;

/**
 * Open Practice Order (POST .../order/{source}/{sourceId}/{orderId}/practice).
 *
 * The page's script opens a blank tab on the click, asks this for the link, and sends the tab there —
 * a form that redirected to Order58 would be blocked by the `form-action 'self'` policy. Without script
 * the form opens this in a new tab, which answers with a page holding the link.
 *
 * Everything the link is built from is read here, from the order the reader is allowed to see; nothing
 * but the order's identity comes from the request. CSRF protects it like every other POST.
 */
readonly class PracticeOrderAction
{
    public function __construct(
        private PracticeOrderLauncher $launcher,
        private JsonResponder $json,
        private WebViewRenderer $viewRenderer,
    ) {}

    public function __invoke(
        #[RouteArgument]
        string $source,
        #[RouteArgument]
        int $sourceId,
        #[RouteArgument]
        int $orderId,
        ServerRequestInterface $request,
    ): ResponseInterface {
        $surface = $this->surface();
        $orderSource = OrderSource::ofOrder($source);
        $result = $orderSource === null
            ? ['url' => null, 'error' => 'That order is not available to you.', 'status' => 404]
            : $this->launcher->launch($orderSource, $sourceId, $orderId, $surface->agentScope);

        if (str_contains($request->getHeaderLine('Accept'), 'application/json')) {
            return $result['url'] !== null
                ? $this->json->json(200, ['url' => $result['url']])
                : $this->json->json($result['status'], ['error' => $result['error']]);
        }

        return $this->viewRenderer
            ->withLayout($surface->layout)
            ->render(__DIR__ . '/practice-continue', ['surface' => $surface, 'result' => $result])
            ->withStatus($result['status']);
    }

    protected function surface(): TrainingSurface
    {
        return TrainingSurface::staff();
    }
}
