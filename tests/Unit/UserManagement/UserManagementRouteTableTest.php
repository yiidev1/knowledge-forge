<?php

declare(strict_types=1);

namespace App\Tests\Unit\UserManagement;

use PHPUnit\Framework\TestCase;

use function dirname;
use function file_get_contents;
use function preg_match_all;
use function strpos;

/**
 * Where User Management is mounted, read from the route table itself.
 *
 * The page, "Login as User" and "Sync Users" sit in the administrator group (RequireAdminMiddleware) and nowhere else;
 * Return to Admin sits in no group, because at that moment the browser is signed in as the Order58 user.
 * The start and the stop are POST only.
 */
final class UserManagementRouteTableTest extends TestCase
{
    public function testThePageAndTheStartAreAdministratorOnly(): void
    {
        $source = self::source();
        $start = strpos($source, '->middleware(RequireAdminMiddleware::class)');
        $end = strpos($source, '->middleware(RequireOrderTestingAccessMiddleware::class)');

        self::assertNotFalse($start);
        self::assertNotFalse($end);

        foreach (['admin.users', 'admin.users.impersonate', 'admin.users.sync'] as $name) {
            $at = strpos($source, "->name('" . $name . "')");
            self::assertNotFalse($at, $name);
            self::assertGreaterThan($start, $at, $name . ' is mounted before the administrator gate');
            self::assertLessThan($end, $at, $name . ' is mounted after the administrator group');
        }

        self::assertStringContainsString("Route::get('/admin/users')", $source);
        self::assertStringContainsString("Route::post('/admin/users/{adminId:\\d{1,18}}/impersonate')", $source);
        self::assertStringContainsString("Route::post('/admin/users/sync')", $source);
    }

    public function testReturnToAdminIsAPublicPostOutsideEveryGroup(): void
    {
        $source = self::source();
        $firstGroup = strpos($source, 'Group::create()');
        $at = strpos($source, "->name('impersonation.stop')");

        self::assertNotFalse($firstGroup);
        self::assertNotFalse($at);
        self::assertLessThan($firstGroup, $at, 'impersonation.stop is in no group');
        self::assertStringContainsString("Route::post('/impersonation/stop')", $source);
    }

    public function testNoOtherAddressNamesTheFeature(): void
    {
        preg_match_all("/->name\\('((?:admin\\.users|impersonation)[^']*)'\\)/", self::source(), $m);

        self::assertSame(['impersonation.stop', 'admin.users', 'admin.users.impersonate', 'admin.users.sync'], $m[1]);
    }

    private static function source(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/config/common/routes.php');
    }
}
