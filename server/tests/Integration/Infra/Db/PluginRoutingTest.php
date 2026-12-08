<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Infra\Db;

use PHPUnit\Framework\TestCase;

/** 插件独立库与最小权限角色夹具入口；未授权时不以宿主库替代。 */
final class PluginRoutingTest extends TestCase
{
    protected function setUp(): void
    {
        $primary = getenv('SAND_TEST_DB_URL');
        $plugin = getenv('SAND_TEST_PLUGIN_DB_URL');
        if (!is_string($primary) || $primary === '' || !is_string($plugin) || $plugin === '') {
            self::markTestSkipped('需要授权的插件独立目标及权限角色');
        }
    }

    public function testSeparateTargetKeepsLedgerAndGrantsIsolated(): void
    {
        self::markTestIncomplete('授权插件独立目标、迁移角色和运行角色夹具尚未提供');
    }
}
