<?php

declare(strict_types=1);

namespace App\UserManagement\Web;

use App\Auth\Application\CurrentAdmin;
use App\Shared\Web\Flash\FlashMessages;
use App\Shared\Web\Support\Redirect;
use App\UserManagement\Application\ImpersonationOutcome;
use App\UserManagement\Application\ImpersonationService;
use App\UserManagement\Domain\UserListQuery;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\UrlGeneratorInterface;

use function ctype_digit;
use function is_array;
use function is_string;
use function mb_substr;
use function parse_str;
use function sprintf;
use function strlen;

/**
 * `POST /admin/users/{adminId}/impersonate` — "Login as User", administrators only (the administrator
 * group's gate), CSRF-checked by the application middleware.
 *
 * Only the id in the address is read, and only as a number; the user's type and status are never taken
 * from the request — {@see ImpersonationService} asks Order58. The optional `return` field is the page's
 * own filter query, re-validated through {@see UserListQuery} so it can only ever become User Management
 * filters.
 */
final readonly class StartAction
{
    public function __construct(
        private ImpersonationService $service,
        private CurrentAdmin $currentAdmin,
        private CurrentRoute $currentRoute,
        private FlashMessages $flash,
        private Redirect $redirect,
        private ResponseFactoryInterface $responses,
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        $raw = $this->currentRoute->getArgument('adminId');
        $targetId = is_string($raw) && ctype_digit($raw) && strlen($raw) <= 18 ? (int) $raw : 0;
        $returnParams = $this->returnParams($request);

        $outcome = $this->service->start($this->currentAdmin->get(), $targetId, $returnParams);

        if ($outcome->is(ImpersonationOutcome::STARTED) && $outcome->role !== null) {
            $status = match ($outcome->status) {
                'active' => '',
                'disable' => ' — the account is disabled in Order58',
                'inactive' => ' — the account is inactive in Order58',
                default => $outcome->status === '' ? '' : ' — account status in Order58: ' . $outcome->status,
            };
            $this->flash->info(sprintf('You are logged in as %s (%s)%s. Use Return to Admin to come back.', $outcome->username, $outcome->role->label(), $status));

            return $this->redirect->afterPost($outcome->role->homeRoute());
        }

        $this->flash->error($outcome->message);

        return $this->responses
            ->createResponse(Status::SEE_OTHER)
            ->withHeader('Location', $this->urlGenerator->generate('admin.users', [], $returnParams));
    }

    /** @return array<string, string> */
    private function returnParams(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        $return = is_array($body) && isset($body['return']) && is_string($body['return']) ? $body['return'] : '';
        parse_str(mb_substr($return, 0, 500), $params);

        return UserListQuery::fromRequest($params)->toParams(true);
    }
}
