<?php

declare(strict_types=1);

namespace App\Agent\Web\Middleware;

use App\Agent\Application\CurrentAgent;
use App\Agent\Domain\AgentIdentityStoreInterface;
use App\Agent\Domain\Order58Role;
use App\Shared\Domain\Exception\NotFoundException;
use App\Shared\Web\Actor\CurrentActor;
use App\Shared\Web\Actor\PracticeStoreScope;
use App\Shared\Web\Support\Redirect;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Yiisoft\Router\CurrentRoute;

use function is_string;

/**
 * The gate in front of the agent mount of AI Order Training (`/agent/ai-training/…`), and nothing else.
 *
 * Two Order58 roles pass it: **agents**, exactly as they did through the agent and practice gates, and
 * **trainees**, for whom AI Order Training is the whole application. Every other address a trainee might
 * type — the agent area, Practice Orders, Order Testing, the administrator pages — sits behind a gate that
 * refuses them and sends them back here.
 *
 * What it checks, on every request:
 *
 * 1. **A session**, or the visitor is sent to the sign-in page.
 * 2. **The role Order58 reported at sign-in**, carried in the session — the source of the permissions, the
 *    sidebar, the landing page and the recorded realm. The local `order58_agents` mirror is not consulted:
 *    it may neither grant access nor change the role. (Revocation of a live session therefore waits for the
 *    session to end — see docs/finalProjectFlow.md §4.13.)
 * 3. **Object-level scope.** A route naming a store (`sourceId`) is refused with a 404 unless
 *    {@see PracticeStoreScope} admits it — the same predicate the listing is built from. Routes addressed
 *    by an attempt id are checked by the training controllers themselves, which admit only the signed-in
 *    person's own attempts on a store in scope.
 * 4. **An actor.** The identity is published through {@see CurrentAgent}, and through {@see CurrentActor}
 *    in the role's own realm — agent or trainee — with Order58's own `admin_id`, so an attempt is recorded
 *    as `AGENT` or `TRAINEE` and attributed to the Order58 account that made it.
 */
final readonly class RequireAiTrainingAccessMiddleware implements MiddlewareInterface
{
    public function __construct(
        private AgentIdentityStoreInterface $agentIdentity,
        private CurrentAgent $currentAgent,
        private CurrentActor $actor,
        private PracticeStoreScope $scope,
        private CurrentRoute $currentRoute,
        private Redirect $redirect,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $identity = $this->agentIdentity->current();

        if ($identity === null) {
            return $this->redirect->toRoute('agent.login.show');
        }

        // The role Order58 reported when this person signed in — never the local mirror's.
        $role = Order58Role::fromUserType($identity->userType);

        if ($role === null) {
            // A session carrying a type that may not sign in: end it rather than guess.
            $this->agentIdentity->clear();

            return $this->redirect->toRoute('agent.login.show');
        }

        if (!$role->canAccessAiTraining()) {
            // An operation user: signed in, but their training lives in the staff mount.
            return $this->redirect->toRoute($role->homeRoute());
        }

        $sourceId = $this->currentRoute->getArgument('sourceId');

        if (is_string($sourceId) && $sourceId !== '' && !$this->scope->admitsStore((int) $sourceId)) {
            throw new NotFoundException('practice_store_not_found', 'No such store.');
        }

        $this->currentAgent->set($identity);

        // Each role in its own realm, so a trainee's attempts are recorded as TRAINEE and an agent's as
        // AGENT — never one as the other.
        if ($role === Order58Role::Trainee) {
            $this->actor->setTrainee($identity->adminId, $identity->displayName);
        } else {
            $this->actor->setAgent($identity->adminId, $identity->displayName);
        }

        return $handler->handle($request);
    }
}
