<?php

declare(strict_types=1);

namespace App\Tests\Unit\Training;

use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function preg_match_all;
use function sort;
use function strpos;
use function substr;
use function substr_count;

/**
 * Where AI Order Training's addresses are mounted, read from the route file.
 *
 * The permission model is placement: staff routes behind the Order Testing gate (administrators and
 * operation users), agent routes behind the agent practice gate (eligible stores only), and no sync
 * address at all under the agent prefix. A route in the wrong group still works and still passes every
 * page test, so the placement itself is what is asserted.
 */
final class AiTrainingRouteTableTest extends TestCase
{
    private const STAFF = [
        'ai-training',
        'ai-training.case-orders.status',
        'ai-training.case-orders.sync',
        'ai-training.order',
        'ai-training.order.practice',
        'ai-training.order.train',
        'ai-training.result',
        'ai-training.result.receipt',
        'ai-training.results',
        'ai-training.session',
        'ai-training.session.call-done',
        'ai-training.session.cancel',
        'ai-training.session.connect',
        'ai-training.session.finish',
        'ai-training.session.heartbeat',
        'ai-training.session.practice',
        'ai-training.session.status',
        'ai-training.session.tool',
        // Setting AI Tool: the reader's own AI voice provider for new trainings.
        'ai-training.settings',
        'ai-training.sync.run',
        'ai-training.sync.start',
        'ai-training.sync.status',
    ];

    private const AGENT = [
        'agent.ai-training',
        // Last Order Result: the reader's own latest completed result.
        'agent.ai-training.last-result',
        'agent.ai-training.order',
        'agent.ai-training.order.practice',
        'agent.ai-training.order.train',
        'agent.ai-training.result',
        'agent.ai-training.result.receipt',
        'agent.ai-training.results',
        'agent.ai-training.session',
        'agent.ai-training.session.call-done',
        'agent.ai-training.session.cancel',
        'agent.ai-training.session.connect',
        'agent.ai-training.session.finish',
        'agent.ai-training.session.heartbeat',
        'agent.ai-training.session.practice',
        // Training call recordings: the recorded call's parts and its close (agents and trainees only).
        'agent.ai-training.session.recording',
        'agent.ai-training.session.recording.finish',
        'agent.ai-training.session.status',
        'agent.ai-training.session.tool',
        'agent.ai-training.settings',
        // Testing Results: the reader's own completed results, grouped by order.
        'agent.ai-training.testing-results',
    ];

    public function testTheStaffAddressesAreExactlyThese(): void
    {
        self::assertSame(self::STAFF, self::names("ai-training[^']*"));
    }

    /** Agents train and see their results; none of their addresses synchronises anything. */
    public function testTheAgentAddressesAreExactlyTheseAndNoneSyncs(): void
    {
        self::assertSame(self::AGENT, self::names("agent\\.ai-training[^']*"));
    }

    public function testStaffAddressesSitBehindTheOrderTestingGate(): void
    {
        $source = self::source();
        $start = strpos($source, '->middleware(RequireOrderTestingAccessMiddleware::class)');
        $end = strpos($source, '->middleware(RequireOrder58SessionMiddleware::class)');

        self::assertNotFalse($start);
        self::assertNotFalse($end);

        foreach (self::STAFF as $name) {
            $at = strpos($source, "->name('" . $name . "')");
            self::assertNotFalse($at, $name);
            self::assertGreaterThan($start, $at, $name . ' is mounted before the Order Testing gate');
            self::assertLessThan($end, $at, $name . ' is mounted after the Order Testing group');
        }
    }

    /**
     * The agent mount sits in its own group behind RequireAiTrainingAccessMiddleware — the gate that admits
     * agents and trainees and nobody else — and every one of its addresses is inside that group.
     */
    public function testAgentAddressesSitBehindTheAiTrainingGate(): void
    {
        $source = self::source();
        $start = strpos($source, '->middleware(RequireAiTrainingAccessMiddleware::class)');

        self::assertNotFalse($start);
        self::assertSame(1, substr_count($source, '->middleware(RequireAiTrainingAccessMiddleware::class)'));

        // The group ends where the next one begins.
        $end = strpos($source, 'Group::create()', $start);
        self::assertNotFalse($end);

        foreach (self::AGENT as $name) {
            $at = strpos($source, "->name('" . $name . "')");
            self::assertNotFalse($at, $name);
            self::assertGreaterThan($start, $at, $name . ' is mounted before the AI training gate');
            self::assertLessThan($end, $at, $name . ' is mounted outside the AI training group');
        }

        // And nothing else is: the group holds exactly the agent AI training addresses.
        preg_match_all("/->name\\('([^']+)'\\)/", substr($source, $start, $end - $start), $matches);
        $inGroup = $matches[1];
        sort($inGroup);
        $expected = self::AGENT;
        sort($expected);
        self::assertSame($expected, $inGroup);
    }

    /** The administrator-only Case Order addresses are still where they were, ahead of the shared gate. */
    public function testTheAdministratorCaseOrderRoutesAreUntouched(): void
    {
        $source = self::source();
        $shared = strpos($source, '->middleware(RequireOrderTestingAccessMiddleware::class)');

        foreach (['order58.case-orders.sync', 'order58.case-orders.status'] as $name) {
            $at = strpos($source, "->name('" . $name . "')");
            self::assertNotFalse($at, $name);
            self::assertLessThan($shared, $at, $name . ' moved out of the administrators\' group');
        }
    }

    /** @return list<string> */
    private static function names(string $pattern): array
    {
        preg_match_all("/->name\\('(" . $pattern . ")'\\)/", self::source(), $matches);

        /** @var list<string> $names */
        $names = $matches[1];
        sort($names);

        return $names;
    }

    private static function source(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/config/common/routes.php');
    }
}
