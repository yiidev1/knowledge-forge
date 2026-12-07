<?php

declare(strict_types=1);

namespace App\Agent\Application;

use App\Agent\Domain\AgentIdentity;
use App\Agent\Domain\Order58Role;
use App\Order58\Contract\Dto\Order58Agent;
use App\Order58\Contract\Dto\Order58ValidationOutcome;
use App\Order58\Contract\Exception\Order58Exception;
use App\Order58\Contract\Order58ClientInterface;
use App\Order58\Contract\Order58CredentialValidatorInterface;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

use function array_values;
use function array_filter;
use function count;
use function mb_strtolower;
use function trim;

/**
 * The second opinion on an Order58 user's credentials, reached only after the Order58 Integration API has
 * explicitly rejected them.
 *
 * **Every fact comes from Order58** — nothing is taken from the local `order58_agents` mirror:
 *
 * 1. **Password** — the fallback validate API says whether the password is right. That is all it can say: its
 *    response carries no `admin_id`, `username`, `user_type` or `status`, and its `account_id` is the
 *    employer account shared by many users, so it is never read.
 * 2. **Identity** — the Integration API's `GET /agents?search=` (the same API and service token the agents
 *    sync uses) lists the accounts holding that login. Exactly one account whose username equals the typed
 *    one, ignoring case as Order58's own sign-in does, must exist — **of any status**: if two accounts share
 *    the name, one disabled, a password the validate API accepts cannot be safely tied to either, so an
 *    ambiguous name is refused. A search that returns more than one page is refused too, because uniqueness
 *    could not be proved.
 * 3. **Status and type** — that account is then read by id (`GET /agents/{admin_id}`); its username must still
 *    match, its `status` must be `active` and its `user_type` an admitted role ({@see Order58Role}: agent,
 *    operation, trainee). A disabled, inactive or unknown account is refused.
 *
 * Anything that is not an answer — the validate API or the Integration API unreachable, our token refused, a
 * malformed body — returns `unavailable`, so the caller leaves the login throttle alone and admits nobody. A
 * real refusal (wrong password, unknown, ambiguous, disabled, inactive, ineligible) returns `rejected`.
 */
final readonly class FallbackAgentAuthenticator
{
    /** The Integration API's largest page; a login matching more accounts than this cannot be proved unique. */
    private const SEARCH_PAGE_SIZE = 500;

    private const REQUIRED_STATUS = 'active';

    public function __construct(
        private Order58CredentialValidatorInterface $validator,
        private Order58ClientInterface $order58,
        private LoggerInterface $logger,
    ) {}

    public function authenticate(
        string $username,
        #[SensitiveParameter]
        string $password,
    ): FallbackAgentAuthentication {
        $validation = $this->validator->validate($username, $password);

        if (!$validation->outcome->isCredentialVerdict()) {
            // We could not ask, or the answer was about us rather than about the password.
            $this->note($validation->outcome->reason());

            return FallbackAgentAuthentication::unavailable($validation->safeMessage);
        }

        if ($validation->outcome === Order58ValidationOutcome::CredentialsRejected) {
            $this->note($validation->outcome->reason());

            return FallbackAgentAuthentication::rejected();
        }

        // The password is right. Who it belongs to — and whether they may sign in — is Order58's answer.
        $login = mb_strtolower(trim($username));

        try {
            $page = $this->order58->searchAgents(trim($username), self::SEARCH_PAGE_SIZE);
        } catch (Order58Exception) {
            $this->note('fallback_identity_unavailable');

            return FallbackAgentAuthentication::unavailable();
        }

        if ($page->pagination->totalPages > 1) {
            $this->note('fallback_identity_unprovable');

            return FallbackAgentAuthentication::rejected();
        }

        $matches = array_values(array_filter(
            $page->items,
            static fn(Order58Agent $a): bool => mb_strtolower(trim($a->username)) === $login,
        ));

        if (count($matches) === 0) {
            $this->note('fallback_account_not_found');

            return FallbackAgentAuthentication::rejected();
        }

        if (count($matches) > 1) {
            $this->note('fallback_account_ambiguous');

            return FallbackAgentAuthentication::rejected();
        }

        try {
            $account = $this->order58->getAgent($matches[0]->adminId);
        } catch (Order58Exception $e) {
            // Gone between the two calls is an unknown account; anything else is "could not verify".
            if ($e->details()->httpStatus === 404) {
                $this->note('fallback_account_not_found');

                return FallbackAgentAuthentication::rejected();
            }

            $this->note('fallback_account_unverified');

            return FallbackAgentAuthentication::unavailable();
        }

        if ($account->adminId !== $matches[0]->adminId || mb_strtolower(trim($account->username)) !== $login) {
            $this->note('fallback_account_mismatch');

            return FallbackAgentAuthentication::rejected();
        }

        if ($account->status !== self::REQUIRED_STATUS || Order58Role::fromUserType($account->userType) === null) {
            $this->note('fallback_account_not_eligible');

            return FallbackAgentAuthentication::rejected();
        }

        $this->note('fallback_login_admitted');

        return FallbackAgentAuthentication::admitted(AgentIdentity::fromAgent($account));
    }

    /**
     * A fixed reason code and nothing else. No username, no password, no token, no upstream payload. The
     * correlation id already ties the line to the request.
     */
    private function note(string $reason): void
    {
        $this->logger->info('agent fallback authentication', ['reason' => $reason]);
    }
}
