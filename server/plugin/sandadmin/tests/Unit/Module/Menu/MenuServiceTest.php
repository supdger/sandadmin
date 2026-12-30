<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Menu;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginManifestLoader;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Module\Menu\MenuService;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;

/** 零插件宿主侧栏：宿主不再内置 SandAI 目录，业务菜单只由插件声明进入。 */
final class MenuServiceTest extends TestCase
{
    public function testZeroPluginSidebarAndCatalogHaveNoBuiltinAiEntries(): void
    {
        $service = $this->service();
        $items = $service->sidebarItems(new OrgActor(1, '超管', null, true, ['*']));

        $keys = [];
        foreach ($items as $item) {
            $keys[] = $item['key'] ?? null;
        }
        self::assertSame(['home', 'system'], $keys);
        $tree = $service->loadTree(null, null);
        self::assertCount(2, $tree['items']);
        self::assertSame('home', $tree['items'][0]['key'] ?? null);
        self::assertSame('system', $tree['items'][1]['key'] ?? null);
        $children = $tree['items'][1]['children'] ?? [];
        self::assertIsArray($children);
        self::assertSame(PermissionRegistry::MENU_KEYS, array_column($children, 'key'));
    }

    private function service(): MenuService
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchAllAssociative')->willReturn([]);
        $connection->method('fetchOne')->willReturn('1');
        $connection->method('getDatabasePlatform')->willReturn(new PostgreSQLPlatform());
        $connection->method('getParams')->willReturn(['serverVersion' => '15.0']);
        return new MenuService(
            $connection,
            new OrgAudit($connection),
            new OrgIdempotency(null),
            new PluginManifestLoader(__DIR__ . '/../../../Fixtures/plugin', static function (string $message): void {
            }),
        );
    }
}
