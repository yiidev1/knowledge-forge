<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared;

use App\Shared\Web\Middleware\SecurityHeadersMiddleware;
use Codeception\Test\Unit;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;
use function PHPUnit\Framework\assertTrue;
use function str_contains;
use function str_repeat;

/**
 * The security-headers middleware stamps every response, and emits HSTS only over HTTPS.
 */
final class SecurityHeadersMiddlewareTest extends Unit
{
    public function testSetsTheStandardSecurityHeaders(): void
    {
        $response = $this->handle('http://localhost/login');

        assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        assertSame('strict-origin-when-cross-origin', $response->getHeaderLine('Referrer-Policy'));
        assertStringContainsString("default-src 'self'", $response->getHeaderLine('Content-Security-Policy'));
        assertStringContainsString("object-src 'none'", $response->getHeaderLine('Content-Security-Policy'));
        assertSame('camera=(), microphone=(), geolocation=(), payment=()', $response->getHeaderLine('Permissions-Policy'));
    }

    public function testHstsIsAbsentOverPlainHttp(): void
    {
        assertFalse($this->handle('http://localhost/login')->hasHeader('Strict-Transport-Security'));
    }

    public function testHstsIsPresentOverHttps(): void
    {
        $response = $this->handle('https://localhost/login');

        assertTrue($response->hasHeader('Strict-Transport-Security'));
        assertStringContainsString('max-age=31536000', $response->getHeaderLine('Strict-Transport-Security'));
    }

    /**
     * The AI training session page and the AI training listing (whose floating AI Customer panel holds the
     * call) may use the microphone — also when the app is mounted under a prefix. Nothing else may.
     */
    public function testOnlyTheTrainingSessionPageAndListingMayUseTheMicrophone(): void
    {
        $id = str_repeat('a', 32);

        foreach (['/ai-training/session/' . $id, '/agent/ai-training/session/' . $id, '/knowledge-forge/ai-training/session/' . $id, '/knowledge-forge/agent/ai-training/session/' . $id, '/ai-training', '/agent/ai-training', '/knowledge-forge/ai-training', '/knowledge-forge/agent/ai-training'] as $path) {
            assertStringContainsString('microphone=(self)', $this->handle('https://example.test' . $path)->getHeaderLine('Permissions-Policy'), $path);
        }

        foreach (['/login', '/ai-training/order/original/1/2', '/ai-training/session/' . $id . '/connect', '/knowledge-forge/ai-training/session/xyz', '/evil/ai-training/session/' . $id . '/x', '/practice-orders', '/order-testing'] as $path) {
            assertStringContainsString('microphone=()', $this->handle('https://example.test' . $path)->getHeaderLine('Permissions-Policy'), $path);
        }
    }

    /**
     * The Gemini Live WebSocket origin is allowed on the AI Order Training pages only (listing and session page,
     * either mount, any prefix), and only a bare origin is ever added — every other page keeps connect-src 'self'.
     */
    public function testTheVoiceWebSocketOriginIsAllowedOnTheTrainingPagesOnly(): void
    {
        $id = str_repeat('b', 32);
        $sources = ['wss://generativelanguage.googleapis.com', "wss://evil.test; script-src *", 'javascript:alert(1)'];

        foreach (['/ai-training', '/agent/ai-training', '/knowledge-forge/ai-training/session/' . $id] as $path) {
            $csp = $this->handle('https://example.test' . $path, $sources)->getHeaderLine('Content-Security-Policy');
            assertStringContainsString("connect-src 'self' wss://generativelanguage.googleapis.com;", $csp, $path);
            assertFalse(str_contains($csp, 'evil.test') || str_contains($csp, 'javascript:'), $path);
        }

        foreach (['/login', '/ai-training/order/original/1/2/results', '/chat'] as $path) {
            assertStringContainsString("connect-src 'self';", $this->handle('https://example.test' . $path, $sources)->getHeaderLine('Content-Security-Policy'), $path);
        }

        // Not configured (no Gemini key): nothing is added anywhere.
        assertStringContainsString("connect-src 'self';", $this->handle('https://example.test/ai-training')->getHeaderLine('Content-Security-Policy'));
    }

    /** @param list<string> $sources */
    private function handle(string $uri, array $sources = []): ResponseInterface
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };

        return (new SecurityHeadersMiddleware($sources))->process(new ServerRequest('GET', $uri), $handler);
    }
}
