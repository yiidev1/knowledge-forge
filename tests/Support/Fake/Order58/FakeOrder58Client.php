<?php

declare(strict_types=1);

namespace App\Tests\Support\Fake\Order58;

use App\Order58\Contract\Dto\Order58Account;
use App\Order58\Contract\Dto\Order58Agent;
use App\Order58\Contract\Dto\Order58AuthResult;
use App\Order58\Contract\Dto\Order58ErrorDetails;
use App\Order58\Contract\Dto\Order58Health;
use App\Order58\Contract\Dto\Order58KnowledgeRecord;
use App\Order58\Contract\Dto\Order58Page;
use App\Order58\Contract\Dto\Order58Pagination;
use App\Order58\Contract\Dto\Order58RuleRecord;
use App\Order58\Contract\Exception\Order58Exception;
use App\Order58\Contract\Exception\Order58RequestFailed;
use App\Order58\Contract\Order58ClientInterface;
use LogicException;
use SensitiveParameter;

use function array_filter;
use function array_values;
use function count;
use function mb_strtolower;
use function str_contains;

/**
 * A programmable {@see Order58ClientInterface} for tests. {@see authenticate()} and the rules list are
 * exercised; the other sync methods throw if a test reaches for them unexpectedly.
 */
final class FakeOrder58Client implements Order58ClientInterface
{
    public ?Order58AuthResult $authResult = null;
    public ?Order58Exception $authException = null;

    /** Usernames authenticate() was called with. Passwords are deliberately never recorded. */
    public array $authenticatedUsernames = [];

    /**
     * Scripted rule pages keyed by requested page number.
     *
     * @var array<int, Order58Page<Order58RuleRecord>>
     */
    public array $rulePages = [];

    /** Thrown by {@see listRules()} when set, to simulate a transport/API failure. */
    public ?Order58Exception $rulesException = null;

    /** @var list<int> Page numbers listRules() was called with, in order. */
    public array $listRulesCalls = [];

    public function authenticate(string $username, #[SensitiveParameter] string $password): Order58AuthResult
    {
        $this->authenticatedUsernames[] = $username;

        if ($this->authException !== null) {
            throw $this->authException;
        }

        return $this->authResult ?? Order58AuthResult::invalid();
    }

    public function health(): Order58Health
    {
        throw new LogicException('health() is not used in this fake.');
    }

    public function listAccounts(int $page, int $perPage): Order58Page
    {
        throw new LogicException('listAccounts() is not used in this fake.');
    }

    public function getAccount(int $id): Order58Account
    {
        throw new LogicException('getAccount() is not used in this fake.');
    }

    public function listAgents(int $page, int $perPage): Order58Page
    {
        throw new LogicException('listAgents() is not used in this fake.');
    }

    /**
     * The Order58 accounts the account-lookup endpoints answer from. Empty by default: Order58 knows nobody.
     *
     * @var list<Order58Agent>
     */
    public array $agents = [];

    /** Set to make `searchAgents()` fail as Order58 being unreachable would. */
    public ?Order58Exception $searchException = null;

    /** How many pages the search claims there are — more than one means uniqueness cannot be proved. */
    public int $searchTotalPages = 1;

    /**
     * A different answer for one id than the search gave, to model the two calls disagreeing.
     *
     * @var array<int, Order58Agent>
     */
    public array $getAgentOverride = [];

    /** Set to make `getAgent()` fail (e.g. a 404 or an outage). */
    public ?Order58Exception $getAgentException = null;

    /** @var list<string> search terms asked for, in order */
    public array $searches = [];

    /** @var list<int> ids looked up, in order */
    public array $lookups = [];

    public function searchAgents(string $term, int $perPage): Order58Page
    {
        $this->searches[] = $term;

        if ($this->searchException !== null) {
            throw $this->searchException;
        }

        $found = array_values(array_filter(
            $this->agents,
            static fn(Order58Agent $a): bool => str_contains(mb_strtolower($a->username), mb_strtolower($term)),
        ));

        return new Order58Page($found, new Order58Pagination(1, $perPage, count($found), $this->searchTotalPages));
    }

    public function getAgent(int $adminId): Order58Agent
    {
        $this->lookups[] = $adminId;

        if ($this->getAgentException !== null) {
            throw $this->getAgentException;
        }

        if (isset($this->getAgentOverride[$adminId])) {
            return $this->getAgentOverride[$adminId];
        }

        foreach ($this->agents as $agent) {
            if ($agent->adminId === $adminId) {
                return $agent;
            }
        }

        throw new Order58RequestFailed(Order58ErrorDetails::of(code: 'request_rejected', safeMessage: 'Order58 rejected the request (404).', httpStatus: 404));
    }

    public function listKnowledge(?int $storeId, int $page, int $perPage): Order58Page
    {
        throw new LogicException('listKnowledge() is not used in this fake.');
    }

    public function getKnowledgeRecord(int $id): Order58KnowledgeRecord
    {
        throw new LogicException('getKnowledgeRecord() is not used in this fake.');
    }

    public function listRules(int $page, int $perPage): Order58Page
    {
        $this->listRulesCalls[] = $page;

        if ($this->rulesException !== null) {
            throw $this->rulesException;
        }

        return $this->rulePages[$page] ?? throw new LogicException('No scripted rule page ' . $page . '.');
    }

    public function getRule(int $id): Order58RuleRecord
    {
        throw new LogicException('getRule() is not used in this fake.');
    }
}
