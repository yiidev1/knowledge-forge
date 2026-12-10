<?php

declare(strict_types=1);

namespace App\Tests\Unit\TrainingReports;

use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * AI Training Reports show every trainee's results, so every one of their addresses — pages and CSV exports alike —
 * must be in the ADMINISTRATORS' route group: operation users, agents and trainees are refused by that gate itself,
 * not by a hidden menu entry. (The gate's own behaviour is covered by its tests and the guest checks of the web test.)
 */
final class TrainingReportsAccessTest extends TestCase
{
    private const ROUTES = [
        'training-reports.overview',
        'training-reports.trainees',
        'training-reports.trainee',
        'training-reports.stores',
        'training-reports.store',
        'training-reports.attempts',
        'training-reports.mistakes',
        'training-reports.providers',
    ];

    public function testEveryReportRouteIsInTheAdministratorGroupOnly(): void
    {
        $groups = $this->topLevelGroups();

        foreach (self::ROUTES as $name) {
            $holders = [];
            foreach ($groups as $gate => $body) {
                if (str_contains($body, "->name('" . $name . "')")) {
                    $holders[] = $gate;
                }
            }

            self::assertSame(['RequireAdminMiddleware'], $holders, $name);
        }
    }

    public function testOperationUsersAreNotOfferedTheMenuEntry(): void
    {
        $sidebar = (string) file_get_contents(dirname(__DIR__, 3) . '/src/Web/Shared/Layout/Admin/_sidebar.php');

        self::assertSame(1, preg_match('/\$operatorMenu = \[([^\]]*)\];/', $sidebar, $m));
        self::assertStringNotContainsString('AI Training Reports', $m[1]);
        self::assertStringContainsString("'label' => 'AI Training Reports'", $sidebar);
        self::assertStringContainsString("'match' => ['training-reports.']", $sidebar, 'its own prefix, so AI Order Training does not light up with it');
    }

    /** @return array<string, string> gate class => the group's source */
    private function topLevelGroups(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/config/common/routes.php');
        preg_match_all('/^    Group::create\(\)/m', $source, $starts, PREG_OFFSET_CAPTURE);
        $offsets = [];
        foreach ($starts[0] as $start) {
            $offsets[] = (int) $start[1];
        }

        $groups = [];
        foreach ($offsets as $i => $offset) {
            $body = isset($offsets[$i + 1]) ? substr($source, $offset, $offsets[$i + 1] - $offset) : substr($source, $offset);
            self::assertSame(1, preg_match('/->middleware\((\w+)::class\)/', $body, $m));
            $groups[$m[1]] = $body;
        }

        self::assertArrayHasKey('RequireAdminMiddleware', $groups);

        return $groups;
    }
}
