<?php

declare(strict_types=1);

namespace App\UserManagement\Web;

use App\Agent\Domain\AgentIdentityStoreInterface;
use App\Auth\Application\CurrentImpersonation;
use App\Auth\Application\ImpersonationStoreInterface;
use App\Shared\Application\Impersonation\ImpersonationMarker;
use App\Shared\Application\Time\AppTimeZone;
use App\Shared\Domain\Clock\ClockInterface;
use App\Shared\Web\Flash\FlashMessages;
use App\Shared\Web\Support\Redirect;
use App\UserManagement\Application\ImpersonationAudit;
use App\UserManagement\Application\ImpersonationService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Router\CurrentRoute;

use function in_array;

/**
 * Runs on every request (application middleware, after the session and CSRF): for a session with no
 * impersonation context it reads one session key and does nothing else.
 *
 * With a context it:
 *  - drops it, unhonoured, if it no longer matches the session (the administrator id is back, or the Order58
 *    identity is gone or different) — so no banner and no way back is ever offered for a stale context;
 *  - ends the whole session when the time limit has passed (the administrator is NOT restored; they sign in
 *    again), and says so on the sign-in page;
 *  - otherwise publishes it to {@see CurrentImpersonation} for the banner (and the two gates' scoped
 *    exception) and to {@see ImpersonationMarker} so rows created now carry `impersonation_session_id`; after
 *    the request it audits any state-changing request (route and ids included), and records an end if the
 *    request ended the impersonation some other way than Return to Admin (sign-out, a revoked session).
 *
 * Authorization is untouched: every gate still decides from the session's identity exactly as before.
 */
final readonly class ImpersonationMiddleware implements MiddlewareInterface
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];
    private const STOP_ROUTE = 'impersonation.stop';

    public function __construct(
        private ImpersonationStoreInterface $impersonation,
        private ImpersonationService $service,
        private AgentIdentityStoreInterface $order58Session,
        private CurrentImpersonation $current,
        private ImpersonationAudit $audit,
        private ClockInterface $clock,
        private CurrentRoute $currentRoute,
        private FlashMessages $flash,
        private Redirect $redirect,
        private AppTimeZone $timeZone,
        private ImpersonationMarker $marker,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $context = $this->impersonation->current();

        if ($context === null) {
            return $handler->handle($request);
        }

        $now = $this->clock->now();
        $invalid = $this->service->invalidReason($context, $now);

        if ($invalid === 'session_mismatch') {
            $this->impersonation->end();
            $this->audit->ended($context, $invalid, $now);

            return $handler->handle($request);
        }

        if ($invalid === 'expired') {
            // A full sign-out: the user's identity and the way back both go, and the id is regenerated.
            $this->order58Session->clear();
            $this->audit->ended($context, $invalid, $now);
            $this->flash->warning('Your "Login as User" session reached its time limit and has ended. Sign in again to continue.');

            return in_array($request->getMethod(), self::SAFE_METHODS, true)
                ? $this->redirect->toRoute('auth.login.show')
                : $this->redirect->afterPost('auth.login.show');
        }

        $expiresAt = $context->expiresAt($this->service->maxMinutes());
        $this->current->set($context, $expiresAt, $this->timeZone->format($expiresAt, 'g:i A T'));
        $this->marker->set($context->sessionId);

        $response = $handler->handle($request);
        $route = $this->currentRoute->getName();

        if ($route !== self::STOP_ROUTE) {
            if (!in_array($request->getMethod(), self::SAFE_METHODS, true)) {
                // The route's own arguments (store, order and attempt ids) — never the body or query string.
                $this->audit->action($context, $request->getMethod(), $request->getUri()->getPath(), $route, $this->currentRoute->getArguments(), $response->getStatusCode(), $this->clock->now());
            }

            if ($this->impersonation->current() === null) {
                $this->audit->ended($context, 'session_cleared', $this->clock->now());
            }
        }

        return $response;
    }
}
