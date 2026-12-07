<?php

declare(strict_types=1);

namespace App\UserManagement\Web;

use App\Shared\Web\Flash\FlashMessages;
use App\Shared\Web\Support\Redirect;
use App\UserManagement\Application\ImpersonationOutcome;
use App\UserManagement\Application\ImpersonationService;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\UrlGeneratorInterface;

/**
 * `POST /impersonation/stop` — Return to Admin. CSRF-checked by the application middleware.
 *
 * Outside every route group on purpose: the person pressing it is, at that moment, signed in as the Order58
 * user, so no administrator gate would admit them. What protects it is that the way back exists only in the
 * server-side session of the browser that started the impersonation; for anybody else — an agent, an
 * operation user, a trainee, a guest — there is nothing to restore and this does nothing but send them to the
 * sign-in page, which forwards a signed-in user to their own home.
 */
final readonly class StopAction
{
    public function __construct(
        private ImpersonationService $service,
        private FlashMessages $flash,
        private Redirect $redirect,
        private ResponseFactoryInterface $responses,
        private UrlGeneratorInterface $urlGenerator,
    ) {}

    public function __invoke(): ResponseInterface
    {
        $outcome = $this->service->stop();

        if ($outcome->is(ImpersonationOutcome::RESTORED)) {
            $this->flash->success('You are back in your administrator account.');

            return $this->responses
                ->createResponse(Status::SEE_OTHER)
                ->withHeader('Location', $this->urlGenerator->generate('admin.users', [], $outcome->returnParams));
        }

        if ($outcome->is(ImpersonationOutcome::SIGN_IN_AGAIN)) {
            $this->flash->warning('The "Login as User" session has ended and your administrator account could not be restored automatically. Sign in again.');
        }

        return $this->redirect->afterPost('auth.login.show');
    }
}
