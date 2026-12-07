<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Tests\Support\FunctionalTester;
use HttpSoft\Message\ServerRequest;

use function PHPUnit\Framework\assertGreaterThanOrEqual;
use function PHPUnit\Framework\assertSame;
use function str_repeat;

/**
 * Every AI Order Training address is behind the gate it was meant for, driven in-process.
 *
 * A guest asking for a staff address is sent to the administrator/operation login; a guest asking for an
 * agent address is sent to the AGENT login — proof each route sits in its own realm's group. And the sync
 * addresses do not exist under the agent prefix at all: an agent cannot synchronise because there is
 * nothing to ask, not merely because a check said no.
 */
final class AiTrainingGateCest
{
    private const STORE = '987655981';
    private const ORDER = '7001';

    public function everyStaffAddressRedirectsAGuestToTheStaffLogin(FunctionalTester $tester): void
    {
        foreach ([
            '/ai-training',
            '/ai-training/order/original/' . self::STORE . '/' . self::ORDER,
            '/ai-training/order/case/' . self::STORE . '/' . self::ORDER,
            '/ai-training/sync/1',
            '/ai-training/case-orders/status',
            '/ai-training/session/' . str_repeat('a', 32),
            '/ai-training/attempt/' . str_repeat('a', 32) . '/result',
            '/ai-training/attempt/' . str_repeat('a', 32) . '/receipt',
        ] as $path) {
            $response = $tester->sendRequest(new ServerRequest(method: 'GET', uri: $path));

            assertSame(302, $response->getStatusCode(), $path);
            assertSame('/login', $response->getHeaderLine('Location'), $path);
        }
    }

    public function everyAgentAddressRedirectsAGuestToTheAgentLogin(FunctionalTester $tester): void
    {
        foreach ([
            '/agent/ai-training',
            '/agent/ai-training/order/original/' . self::STORE . '/' . self::ORDER,
            '/agent/ai-training/order/case/' . self::STORE . '/' . self::ORDER,
            '/agent/ai-training/session/' . str_repeat('a', 32),
            '/agent/ai-training/attempt/' . str_repeat('a', 32) . '/result',
            '/agent/ai-training/attempt/' . str_repeat('a', 32) . '/receipt',
        ] as $path) {
            $response = $tester->sendRequest(new ServerRequest(method: 'GET', uri: $path));

            assertSame(302, $response->getStatusCode(), $path);
            assertSame('/agent/login', $response->getHeaderLine('Location'), $path . ' must be behind the AGENT gate');
        }
    }

    /** No sync address exists for agents: the router has nothing to answer with. */
    public function theAgentPrefixHasNoSyncAddress(FunctionalTester $tester): void
    {
        foreach ([
            '/agent/ai-training/sync/1',
            '/agent/ai-training/case-orders/status',
            '/agent/order-testing/sync-demo-orders',
        ] as $path) {
            $response = $tester->sendRequest(new ServerRequest(method: 'GET', uri: $path));

            assertSame(404, $response->getStatusCode(), $path . ' must not exist for an agent');
        }
    }

    /** The writes refuse a guest whatever answers first — the token check or the gate. */
    public function theWritesRefuseAGuest(FunctionalTester $tester): void
    {
        foreach ([
            '/ai-training/sync',
            '/ai-training/sync/1/run',
            '/ai-training/case-orders/sync',
            '/ai-training/order/original/' . self::STORE . '/' . self::ORDER . '/practice',
            '/agent/ai-training/order/original/' . self::STORE . '/' . self::ORDER . '/practice',
        ] as $path) {
            $response = $tester->sendRequest(new ServerRequest(method: 'POST', uri: $path));

            assertGreaterThanOrEqual(300, $response->getStatusCode(), 'POST ' . $path);
        }
    }
}
