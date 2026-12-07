<?php

declare(strict_types=1);

namespace App\Tests\Unit\Agent;

use App\Agent\Application\AgentLoginService;
use App\Agent\Application\FallbackAgentAuthenticator;
use App\Agent\Web\Middleware\RequireAgentMiddleware;
use App\Agent\Web\Middleware\RequireAiTrainingAccessMiddleware;
use App\Web\SignIn\SignInService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionNamedType;

use function dirname;
use function file_get_contents;
use function str_contains;

/**
 * Signing in is Order58's decision alone.
 *
 * Neither sign-in path — the Integration API, nor the fallback validate API with the account read back from the
 * Integration API — may consult the local `order58_agents` mirror for identity, status, type or eligibility, and
 * neither may the agent area's or the AI Order Training gate's role decision. Pinned on the constructors (no mirror
 * reader, no database connection) and on the source (no mirror table, no mirror reader), so a later edit that
 * quietly re-introduces the mirror into sign-in fails here.
 */
final class SignInReadsNoMirrorTest extends TestCase
{
    private const SIGN_IN_PATH = [
        AgentLoginService::class,
        FallbackAgentAuthenticator::class,
        SignInService::class,
        RequireAgentMiddleware::class,
        RequireAiTrainingAccessMiddleware::class,
    ];

    private const FORBIDDEN_DEPENDENCIES = [
        'App\\Agent\\Domain\\AgentEligibilityReaderInterface',
        'App\\Agent\\Infrastructure\\DbAgentEligibilityReader',
        'Yiisoft\\Db\\Connection\\ConnectionInterface',
    ];

    public function testNoSignInClassDependsOnTheMirrorOrTheDatabase(): void
    {
        foreach (self::SIGN_IN_PATH as $class) {
            foreach ((new ReflectionClass($class))->getConstructor()?->getParameters() ?? [] as $parameter) {
                $type = $parameter->getType();
                $name = $type instanceof ReflectionNamedType ? $type->getName() : (string) $type;

                self::assertNotContains($name, self::FORBIDDEN_DEPENDENCIES, $class . ' takes ' . $name);
            }
        }
    }

    public function testNoSignInClassNamesTheMirror(): void
    {
        foreach (self::SIGN_IN_PATH as $class) {
            $file = (string) (new ReflectionClass($class))->getFileName();
            $source = (string) file_get_contents($file);

            foreach (['{{%order58_agents}}', 'currentRoleFor(', 'EligibilityReader'] as $needle) {
                self::assertFalse(str_contains($source, $needle), $class . ' mentions ' . $needle);
            }
        }

        self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/src/Agent/Infrastructure/DbTrustedAgentDirectory.php');
    }
}
