<?php

declare(strict_types=1);

namespace App\UserManagement\Web;

use App\Auth\Application\CurrentAdmin;
use App\Shared\Web\Flash\FlashMessages;
use App\UserManagement\Application\ImmediateUserSync;
use App\UserManagement\Application\UserSyncResult;
use App\UserManagement\Domain\UserListQuery;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\UrlGeneratorInterface;
use Yiisoft\Session\SessionInterface;

use function function_exists;
use function is_array;
use function is_string;
use function json_encode;
use function mb_substr;
use function parse_str;
use function set_time_limit;
use function sprintf;
use function str_contains;

use const JSON_THROW_ON_ERROR;

/**
 * `POST /admin/users/sync` — "Sync Users", administrators only (administrator group), CSRF-checked.
 *
 * Runs the existing Order58 agents sync now, in this request ({@see ImmediateUserSync}) — no queued job, no
 * worker. The page calls it with `fetch` (Accept: application/json) and gets the outcome as JSON: on success
 * it reloads the same list — filters and page kept — with `synced=<run id>`, which shows the counts; on a
 * failure or a sync already in progress it shows the message and re-enables the button. A plain form post
 * (no script) gets the same outcome as a redirect.
 */
final readonly class SyncUsersAction
{
    public function __construct(
        private ImmediateUserSync $sync,
        private CurrentAdmin $currentAdmin,
        private FlashMessages $flash,
        private ResponseFactoryInterface $responses,
        private UrlGeneratorInterface $urlGenerator,
        private SessionInterface $session,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        if (function_exists('set_time_limit')) {
            // A full directory is a few pages of the Integration API; this only guards a slow upstream.
            @set_time_limit(300);
        }

        $params = $this->returnParams($request);
        $adminId = $this->currentAdmin->get()->id();
        // The administrator is already resolved; release the session lock so their other tabs stay usable
        // while the sync runs (PHP holds a session open request-exclusively).
        $this->session->close();
        $result = $this->sync->run($adminId);
        $wantsJson = str_contains($request->getHeaderLine('Accept'), 'application/json');

        if ($result->kind === UserSyncResult::COMPLETED && $result->runId !== null) {
            $listUrl = $this->urlGenerator->generate('admin.users', [], $params + ['synced' => (string) $result->runId]);

            if ($wantsJson) {
                return $this->json(Status::OK, ['ok' => true, 'runId' => $result->runId, 'redirect' => $listUrl]);
            }

            return $this->responses->createResponse(Status::SEE_OTHER)->withHeader('Location', $listUrl);
        }

        $message = $result->kind === UserSyncResult::BUSY
            ? 'An Order58 user (agents) sync is already queued or running — from the schedule, Order58 Data Management or another tab. Try again when it has finished.'
            : sprintf('The user sync failed (%s). Users saved before the failure are kept; nothing else changed. Try again in a moment.', $result->errorCode ?? 'error');

        if ($wantsJson) {
            return $this->json($result->kind === UserSyncResult::BUSY ? Status::CONFLICT : Status::OK, [
                'ok' => false,
                'busy' => $result->kind === UserSyncResult::BUSY,
                'message' => $message,
            ]);
        }

        $this->flash->error($message);

        return $this->responses
            ->createResponse(Status::SEE_OTHER)
            ->withHeader('Location', $this->urlGenerator->generate('admin.users', [], $params));
    }

    /** @return array<string, string> */
    private function returnParams(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        $return = is_array($body) && isset($body['return']) && is_string($body['return']) ? $body['return'] : '';
        parse_str(mb_substr($return, 0, 500), $params);

        return UserListQuery::fromRequest($params)->toParams(true);
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body): ResponseInterface
    {
        $response = $this->responses->createResponse($status)
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
        $response->getBody()->write(json_encode($body, JSON_THROW_ON_ERROR));

        return $response;
    }
}
