<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Menu;

use PHPUnit\Framework\TestCase;
use Sandadmin\Contract\Generated\PermissionRegistry;

/** 默认后台菜单树必须中文、无重复，并且每个清单入口都有前端落地路由。 */
final class MenuSidebarContractTest extends TestCase
{
    public function testSidebarEntriesAreChineseUniqueAndRoutable(): void
    {
        $keys = [];
        $paths = [];
        foreach (PermissionRegistry::SIDEBAR as $menu) {
            self::assertArrayNotHasKey($menu['key'], $keys);
            self::assertMatchesRegularExpression('/\p{Han}/u', $menu['title']);
            self::assertStringStartsWith('/', $menu['path']);
            self::assertArrayNotHasKey($menu['path'], $paths);
            $keys[$menu['key']] = true;
            $paths[$menu['path']] = true;
        }
        self::assertGreaterThanOrEqual(10, count($keys));

        $root = dirname(__DIR__, 7);
        $routeFiles = glob($root . '/admin-web/src/routes/modules/*.tsx');
        self::assertIsArray($routeFiles);
        self::assertNotEmpty($routeFiles);
        $routeFiles[] = $root . '/admin-web/src/routes/paths.ts';
        $source = '';
        foreach ($routeFiles as $file) {
            $contents = file_get_contents($file);
            self::assertIsString($contents);
            $source .= $contents . "\n";
        }
        foreach (array_keys($paths) as $path) {
            self::assertStringContainsString("'" . $path . "'", $source, '菜单死链：' . $path);
        }
    }
}
