<?php

declare(strict_types=1);

namespace App\UserManagement\Web;

use App\Web\Shared\Layout\Admin\AdminAsset;
use Yiisoft\Assets\AssetBundle;

/**
 * User Management's page styles and confirmation dialog, and the impersonation banner's styles (the two
 * layouts register this bundle only while an impersonation is in force). Everything is prefixed `um-`, so
 * no other page is affected. A file rather than an inline script: the CSP is `script-src 'self'`.
 */
final class UserManagementAsset extends AssetBundle
{
    public ?string $basePath = '@assets/user-management';
    public ?string $baseUrl = '@assetsUrl/user-management';
    public ?string $sourcePath = '@assetsSource/user-management';

    public array $depends = [AdminAsset::class];
    public array $css = ['user-management.css'];
    public array $js = ['user-management.js'];
}
