<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserManagement;

use App\Agent\Domain\AgentIdentity;
use App\Agent\Domain\Order58Role;
use App\Agent\Infrastructure\SessionAgentIdentityStore;
use App\Auth\Application\ImpersonationContext;
use App\Auth\Domain\AdminUser;
use App\Auth\Infrastructure\SessionAdminIdentityStore;
use App\Auth\Infrastructure\SessionImpersonationStore;
use App\Order58\Contract\Dto\Order58Agent;
use App\Order58\Contract\Dto\Order58ErrorDetails;
use App\Order58\Contract\Exception\Order58TransportFailed;
use App\Shared\Application\Correlation\CorrelationId;
use App\Tests\Support\Fake\Ai\CapturingLogger;
use App\Tests\Support\Fake\Auth\InMemoryAdminUserRepository;
use App\Tests\Support\Fake\Order58\FakeOrder58Client;
use App\Tests\Support\Fake\Shared\RecordingSession;
use App\Tests\Support\Fake\UserManagement\InMemoryImpersonationAuditRepository;
use App\Tests\Support\MutableClock;
use App\UserManagement\Application\ImpersonationAudit;
use App\UserManagement\Application\ImpersonationOutcome;
use App\UserManagement\Application\ImpersonationService;
use App\UserManagement\Application\ImpersonationSettings;
use PHPUnit\Framework\TestCase;

/**
 * "Login as User": Order58 says who the account is and which type (any status may be acted as); the start is
 * audited before anything switches; the session switch never leaves the administrator id active beside the
 * user's; the way back is honoured only while it is intact; no sign-in is recorded.
 */
final class ImpersonationServiceTest extends TestCase
{
    private const TARGET = 501;

    private RecordingSession $session;
    private FakeOrder58Client $order58;
    private InMemoryAdminUserRepository $admins;
    private CapturingLogger $logger;
    private MutableClock $clock;
    private SessionAdminIdentityStore $adminStore;
    private SessionAgentIdentityStore $agentStore;
    private SessionImpersonationStore $store;
    private InMemoryImpersonationAuditRepository $records;
    private AdminUser $admin;

    protected function setUp(): void
    {
        $this->session = new RecordingSession();
        $this->order58 = new FakeOrder58Client();
        $this->admins = new InMemoryAdminUserRepository();
        $this->logger = new CapturingLogger();
        $this->clock = new MutableClock('2026-12-07 10:00:00');
        $this->adminStore = new SessionAdminIdentityStore($this->session);
        $this->agentStore = new SessionAgentIdentityStore($this->session);
        $this->store = new SessionImpersonationStore($this->session);
        $this->records = new InMemoryImpersonationAuditRepository();
        $this->admin = $this->admins->add('boss', 'hash');
        $this->adminStore->store($this->admin->id());
    }

    public function testAnActiveTraineeIsActedAsWithoutTheAdministratorIdInTheSession(): void
    {
        $this->order58->agents = [$this->account('trainee')];

        $outcome = $this->service()->start($this->admin, self::TARGET, ['q' => 'x']);

        self::assertTrue($outcome->is(ImpersonationOutcome::STARTED));
        self::assertSame(Order58Role::Trainee, $outcome->role);
        self::assertNull($this->adminStore->currentId(), 'the administrator id is out of the active session');
        self::assertSame(self::TARGET, $this->agentStore->current()?->adminId);
        self::assertSame('trainee', $this->agentStore->current()?->userType);
        $context = $this->store->current();
        self::assertNotNull($context);
        self::assertSame($this->admin->id(), $context->adminId);
        self::assertSame('boss', $context->adminUsername);
        self::assertSame(['q' => 'x'], $context->returnParams);
        self::assertSame([self::TARGET], $this->order58->lookups, 'Order58 was asked, by id, exactly once');
        self::assertGreaterThanOrEqual(3, count(array_keys($this->session->events, 'session.regenerateId', true)), 'the id is regenerated on the switch');
        self::assertStringContainsString('impersonation started', $this->logger->everything());
        self::assertSame(1, $context->sessionId, 'the context names its audit row');
        self::assertSame('active', $context->targetStatus);
        self::assertSame(['admin_user_id' => $this->admin->id(), 'admin_username' => 'boss', 'target_admin_id' => self::TARGET, 'target_username' => 'person', 'target_user_type' => 'trainee', 'target_status' => 'active'], array_intersect_key($this->records->sessions[1], array_flip(['admin_user_id', 'admin_username', 'target_admin_id', 'target_username', 'target_user_type', 'target_status'])));
        self::assertStringContainsString($context->publicId, $this->logger->everything(), 'log and table share the impersonation id');
    }

    /**
     * Administrator impersonation is not refused for status: inactive and disabled accounts may be acted as,
     * their status is recorded and shown, and nothing changes the account in Order58.
     *
     * @dataProvider everyStatus
     */
    public function testEveryStatusMayBeActedAs(string $type, string $status): void
    {
        $this->order58->agents = [new Order58Agent(self::TARGET, 'person', 'P', 'Erson', null, null, null, $status, $type, 21, null, 'h', [])];

        $outcome = $this->service()->start($this->admin, self::TARGET);

        self::assertTrue($outcome->is(ImpersonationOutcome::STARTED), $type . '/' . $status);
        self::assertSame($status, $outcome->status);
        self::assertSame($status, $this->agentStore->current()?->status);
        self::assertSame($status, $this->store->current()?->targetStatus);
        self::assertSame($status, $this->records->sessions[1]['target_status']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function everyStatus(): iterable
    {
        foreach (['agent', 'operation', 'trainee'] as $type) {
            foreach (['active', 'inactive', 'disable'] as $status) {
                yield $type . ' ' . $status => [$type, $status];
            }
        }
    }

    public function testAgentAndOperationUsersLandInTheirOwnPanels(): void
    {
        $this->order58->agents = [$this->account('agent')];
        self::assertSame('agent.home', $this->service()->start($this->admin, self::TARGET)->role?->homeRoute());

        $this->setUp();
        $this->order58->agents = [$this->account('operation')];
        self::assertSame('order-testing', $this->service()->start($this->admin, self::TARGET)->role?->homeRoute());
    }

    /** @dataProvider refusals */
    public function testRefusedAccountsChangeNothing(string $reason, ?Order58Agent $account, int $target): void
    {
        $this->order58->agents = $account === null ? [] : [$account];

        $outcome = $this->service()->start($this->admin, $target);

        self::assertTrue($outcome->is(ImpersonationOutcome::REFUSED));
        self::assertSame($reason, $outcome->reason);
        $this->assertStillTheAdministrator();
        self::assertStringContainsString('"reason":"' . $reason . '"', $this->dump());
        self::assertSame([], $this->records->sessions, 'no session row for a refusal');
        self::assertSame($reason, $this->records->events[0]['reason'] ?? null, 'the refusal is recorded');
    }

    /** @return iterable<string, array{string, ?Order58Agent, int}> */
    public static function refusals(): iterable
    {
        $account = static fn(string $type, string $status = 'active'): Order58Agent => new Order58Agent(self::TARGET, 'person', 'P', 'Erson', null, null, null, $status, $type, 21, null, 'h', []);

        yield 'merchant' => ['unsupported_type', $account('merchant'), self::TARGET];
        yield 'PreTraining (case-sensitive allow-list)' => ['unsupported_type', $account('PreTraining'), self::TARGET];
        yield 'unknown to Order58' => ['not_found', null, self::TARGET];
        yield 'not a valid id' => ['invalid_id', null, 0];
    }

    public function testOrder58BeingUnreachableRefuses(): void
    {
        $this->order58->getAgentException = new Order58TransportFailed(Order58ErrorDetails::of('server_error', 'down', 500, true));

        self::assertSame('order58_unavailable', $this->service()->start($this->admin, self::TARGET)->reason);
        $this->assertStillTheAdministrator();
    }

    public function testOrder58AnsweringForAnotherAccountRefuses(): void
    {
        $this->order58->getAgentOverride[self::TARGET] = new Order58Agent(999, 'other', null, null, null, null, null, 'active', 'agent', 21, null, 'h', []);

        self::assertSame('id_mismatch', $this->service()->start($this->admin, self::TARGET)->reason);
        $this->assertStillTheAdministrator();
    }

    /** Nothing starts unaudited: if the session row cannot be written, the session does not switch. */
    public function testAnImpersonationThatCannotBeAuditedDoesNotStart(): void
    {
        $this->order58->agents = [$this->account('agent')];
        $this->records->failOpen = true;

        self::assertSame('audit_unavailable', $this->service()->start($this->admin, self::TARGET)->reason);
        $this->assertStillTheAdministrator();
    }

    public function testNoNestedImpersonation(): void
    {
        $this->order58->agents = [$this->account('agent')];
        $this->service()->start($this->admin, self::TARGET);

        $second = $this->service()->start($this->admin, self::TARGET);

        self::assertSame('already_impersonating', $second->reason);
        self::assertSame(self::TARGET, $this->agentStore->current()?->adminId);
    }

    public function testReturnToAdminRestoresTheAdministratorAndKeepsTheFilters(): void
    {
        $this->order58->agents = [$this->account('trainee')];
        $this->service()->start($this->admin, self::TARGET, ['type' => 'trainee', 'page' => '2']);
        $this->clock->advance('+10 minutes');

        $outcome = $this->service()->stop();

        self::assertTrue($outcome->is(ImpersonationOutcome::RESTORED));
        self::assertSame(['type' => 'trainee', 'page' => '2'], $outcome->returnParams);
        $this->assertStillTheAdministrator();
        self::assertStringContainsString('"reason":"returned"', $this->dump());
        self::assertStringContainsString('"duration_seconds":600', $this->dump());
        self::assertSame('returned', $this->records->sessions[1]['end_reason']);
        self::assertSame(600, $this->records->sessions[1]['duration_seconds']);
        self::assertTrue($this->service()->stop()->is(ImpersonationOutcome::NOT_IMPERSONATING), 'a second press restores nothing');
    }

    public function testADeactivatedAdministratorIsNotRestored(): void
    {
        $this->order58->agents = [$this->account('agent')];
        $this->service()->start($this->admin, self::TARGET);
        $this->admins = new InMemoryAdminUserRepository(); // the account is gone

        $outcome = $this->service()->stop();

        self::assertTrue($outcome->is(ImpersonationOutcome::SIGN_IN_AGAIN));
        $this->assertNobody();
    }

    public function testPastTheTimeLimitNothingIsRestored(): void
    {
        $this->order58->agents = [$this->account('agent')];
        $this->service()->start($this->admin, self::TARGET);
        $this->clock->advance('+61 minutes');

        self::assertSame('expired', $this->service()->stop()->reason);
        $this->assertNobody();
        self::assertSame('expired', $this->records->sessions[1]['end_reason']);
    }

    /** A genuine sign-in, a sign-out or a sign-in to the other realm always ends the impersonation. */
    public function testStoringOrClearingAnyIdentityDropsTheContext(): void
    {
        foreach ([
            fn() => $this->agentStore->store(new AgentIdentity(77, 'genuine', 'Genuine', null, 'active', 'agent')),
            fn() => $this->agentStore->clear(),
            fn() => $this->adminStore->store($this->admin->id()),
            fn() => $this->adminStore->clear(),
        ] as $i => $action) {
            $this->setUp();
            $this->order58->agents = [$this->account('agent')];
            $this->service()->start($this->admin, self::TARGET);
            self::assertNotNull($this->store->current());

            $action();

            self::assertNull($this->store->current(), 'case ' . $i);
            self::assertTrue($this->service()->stop()->is(ImpersonationOutcome::NOT_IMPERSONATING), 'case ' . $i);
        }
    }

    /** A context that no longer matches the session's identity is never honoured. */
    public function testAMismatchedContextIsNotHonoured(): void
    {
        $this->order58->agents = [$this->account('agent')];
        $this->service()->start($this->admin, self::TARGET);
        $this->session->set('kf.agent', (new AgentIdentity(77, 'someone-else', 'X', null, 'active', 'agent'))->toArray());

        self::assertSame('session_mismatch', $this->service()->stop()->reason);
        $this->assertNobody();
    }

    public function testTheContextNeverHoldsCredentialsAndRejectsMalformedData(): void
    {
        $this->order58->agents = [$this->account('agent')];
        $this->service()->start($this->admin, self::TARGET);

        $stored = $this->session->get('kf.impersonation');
        self::assertIsArray($stored);
        self::assertSame(['admin_id', 'admin_username', 'target_admin_id', 'target_username', 'target_user_type', 'started_at', 'return_params', 'session_id', 'public_id', 'target_status'], array_keys($stored));
        self::assertNull(ImpersonationContext::fromArray(['admin_id' => '1'] + $stored));
        self::assertNull(ImpersonationContext::fromArray(['target_admin_id' => 0] + $stored));
    }

    private function service(): ImpersonationService
    {
        return new ImpersonationService(
            $this->order58,
            $this->adminStore,
            $this->agentStore,
            $this->store,
            $this->admins,
            new ImpersonationAudit($this->logger, new CorrelationId('test-correlation'), $this->records),
            new ImpersonationSettings(60),
            $this->clock,
        );
    }

    private function account(string $type): Order58Agent
    {
        return new Order58Agent(self::TARGET, 'person', 'P', 'Erson', null, null, null, 'active', $type, 21, null, 'h', []);
    }

    private function dump(): string
    {
        return $this->logger->everything();
    }

    private function assertStillTheAdministrator(): void
    {
        self::assertSame($this->admin->id(), $this->adminStore->currentId());
        self::assertNull($this->agentStore->current());
        self::assertNull($this->store->current());
    }

    private function assertNobody(): void
    {
        self::assertNull($this->adminStore->currentId());
        self::assertNull($this->agentStore->current());
        self::assertNull($this->store->current());
    }
}
