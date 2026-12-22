<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Unit\Module\Menu;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use PHPUnit\Framework\TestCase;
use Sandadmin\Application\Plugin\PluginManifestLoader;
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
        self::assertSame([], $this->matchingKeys($items, static fn(string $key): bool => $key === 'ai' || str_starts_with($key, 'ai:')));

        $tree = $service->loadTree(null, null);
        self::assertSame([], $this->matchingKeys($tree['items'], static fn(string $key): bool => $key === 'ai' || str_starts_with($key, 'ai:')));
    }

    /**
     * @param array<mixed, mixed> $items
     * @param callable(string): bool $matches
     *
     * @return list<string>
     */
    private function matchingKeys(array $items, callable $matches): array
    {
        $found = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $key = $item['key'] ?? null;
            if (is_string($key) && $matches($key)) {
                $found[] = $key;
            }
            $children = $item['children'] ?? [];
            if (is_array($children)) {
                foreach ($this->matchingKeys($children, $matches) as $childKey) {
                    $found[] = $childKey;
                }
            }
        }

        return $found;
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
