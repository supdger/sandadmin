<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Tests\Integration\Module\Menu;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Sandadmin\Infra\Db\DatabaseUrlParser;
use Sandadmin\Infra\Db\SqlDialect;
use PHPUnit\Framework\TestCase;
use Sandadmin\Http\BizKernel;
use Sandadmin\Module\Menu\MenuException;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgSql;

/** 菜单分组和外链要落库；失败必须是 4xx，不能是成功。 */
final class MenuFlowTest extends TestCase
{
    private static Connection $conn;
    private static BizKernel $kernel;
    private OrgActor $actor;

    public static function setUpBeforeClass(): void
    {
        $url = getenv('SAND_TEST_DB_URL');
        if (!is_string($url) || $url === '') {
            self::markTestSkipped('需要 SAND_TEST_DB_URL 指向 PostgreSQL');
        }
        self::$conn = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        self::$kernel = BizKernel::fromConnection(self::$conn);
        self::wipe();
    }

    public static function tearDownAfterClass(): void
    {
        if (isset(self::$conn)) {
            self::wipe();
            self::$conn->close();
        }
    }

    protected function setUp(): void
    {
        self::wipe();
        $this->actor = new OrgActor(0, '测试账号', null, true, ['*']);
    }

    public function testGroupAndLinkAreStored(): void
    {
        $group = self::$kernel->menus->createGroup(
            ['title' => '测分组'],
            $this->actor,
            'req-m1',
            '127.0.0.1',
            null,
            null,
        );
        $groupKey = $group['key'];
        $this->assertNotSame('', $groupKey);
        $stored = OrgSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_menu_custom WHERE menu_key = ? AND kind = \'group\' AND title = \'测分组\'',
            [$groupKey],
        ));
        $this->assertSame(1, $stored);

        $link = self::$kernel->menus->createLink(
            ['title' => '测链接', 'url' => 'https://example.com/a', 'parent_key' => $groupKey],
            $this->actor,
            'req-m2',
            '127.0.0.1',
            null,
            null,
        );
        $linkKey = $link['key'];
        $this->assertSame(1, OrgSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_menu_custom WHERE menu_key = ? AND kind = \'link\' AND parent_key = ?',
            [$linkKey, $groupKey],
        )));

        $tree = self::$kernel->menus->loadTree(null, null);
        $this->assertGreaterThan(0, count($tree['items']));
        $foundGroup = false;
        foreach ($tree['items'] as $item) {
            if (($item['key'] ?? null) === $groupKey) {
                $foundGroup = true;
                $children = $item['children'] ?? [];
                $this->assertIsArray($children);
                $titles = [];
                foreach ($children as $child) {
                    if (is_array($child)) {
                        $titles[] = $child['title'] ?? null;
                    }
                }
                $this->assertContains('测链接', $titles);
            }
        }
        $this->assertTrue($foundGroup);

        self::$kernel->menus->updateNode($groupKey, ['title' => '测分组改'], $this->actor, 'req-m3', '127.0.0.1', null);
        $this->assertSame('测分组改', OrgSql::str(self::$conn->fetchOne(
            'SELECT title FROM sand_system_menu_custom WHERE menu_key = ?',
            [$groupKey],
        )));

        self::$kernel->menus->removeNode($linkKey, $this->actor, 'req-m4', '127.0.0.1', null);
        self::$kernel->menus->removeNode($groupKey, $this->actor, 'req-m5', '127.0.0.1', null);
        $this->assertSame(0, OrgSql::int(self::$conn->fetchOne(
            'SELECT COUNT(*) FROM sand_system_menu_custom WHERE menu_key IN (?, ?)',
            [$groupKey, $linkKey],
        )));
    }

    public function testMoveUsesInsertionIndexAndKeepsSiblingOrderUnique(): void
    {
        $group = self::$kernel->menus->createGroup(
            ['title' => '测排序组'],
            $this->actor,
            'req-sort-group',
            '127.0.0.1',
            null,
            null,
        );
        $keys = [];
        foreach (['测排序甲', '测排序乙', '测排序丙'] as $index => $title) {
            $link = self::$kernel->menus->createLink(
                ['title' => $title, 'url' => 'https://example.com/' . $index, 'parent_key' => $group['key']],
                $this->actor,
                'req-sort-' . $index,
                '127.0.0.1',
                null,
                null,
            );
            $keys[$title] = $link['key'];
        }

        self::$kernel->menus->moveNode(
            $keys['测排序丙'],
            ['parent_key' => $group['key'], 'index' => 0],
            $this->actor,
            'req-sort-move',
            '127.0.0.1',
            null,
        );

        $rows = self::$conn->fetchAllAssociative(
            'SELECT title, sort FROM sand_system_menu_custom WHERE parent_key = ? ORDER BY sort, menu_key',
            [$group['key']],
        );
        self::assertSame(['测排序丙', '测排序甲', '测排序乙'], array_map(static fn (array $row): string => OrgSql::str($row['title'] ?? null), $rows));
        self::assertSame([1, 2, 3], array_map(static fn (array $row): int => OrgSql::int($row['sort'] ?? null), $rows));
    }

    public function testMoveCustomRootUsesMergedTreePosition(): void
    {
        $group = self::$kernel->menus->createGroup(
            ['title' => '测根分组'],
            $this->actor,
            'req-root-sort-group',
            '127.0.0.1',
            null,
            null,
        );

        self::$kernel->menus->moveNode(
            $group['key'],
            ['parent_key' => null, 'index' => 2],
            $this->actor,
            'req-root-sort-move',
            '127.0.0.1',
            null,
        );

        $keys = self::rootKeys(self::$kernel->menus->loadTree(null, null)['items']);
        self::assertSame(['home', 'system', $group['key']], array_slice($keys, 0, 3));
        self::assertSame(
            2,
            OrgSql::int(self::$conn->fetchOne("SELECT COUNT(*) FROM sand_system_menu_override WHERE menu_key IN ('home', 'system') AND sort IS NOT NULL")),
            '两个内置根节点都应写入排序覆盖',
        );

        self::$kernel->menus->moveNode(
            $group['key'],
            ['parent_key' => null, 'index' => 1],
            $this->actor,
            'req-root-sort-back',
            '127.0.0.1',
            null,
        );
        $keys = self::rootKeys(self::$kernel->menus->loadTree(null, null)['items']);
        self::assertSame(['home', $group['key'], 'system'], array_slice($keys, 0, 3));
    }

    public function testMoveCatalogGroupAndPageArePersisted(): void
    {
        $group = self::$kernel->menus->createGroup(
            ['title' => '测目录落点'],
            $this->actor,
            'req-catalog-target-group',
            '127.0.0.1',
            null,
            null,
        );
        self::$kernel->menus->moveNode(
            'system',
            ['parent_key' => null, 'index' => 2],
            $this->actor,
            'req-catalog-root-move',
            '127.0.0.1',
            null,
        );
        self::assertSame(['home', $group['key'], 'system'], array_slice(self::rootKeys(self::$kernel->menus->loadTree(null, null)['items']), 0, 3));

        self::$kernel->menus->moveNode(
            'system:user',
            ['parent_key' => $group['key'], 'index' => 0],
            $this->actor,
            'req-catalog-page-move',
            '127.0.0.1',
            null,
        );
        $tree = self::$kernel->menus->loadTree(null, null)['items'];
        self::assertSame('system:user', self::firstChildKey($tree, $group['key']));
        self::assertSame($group['key'], OrgSql::str(self::$conn->fetchOne(
            "SELECT parent_key FROM sand_system_menu_override WHERE menu_key = 'system:user'",
        )));

        self::$kernel->menus->moveNode(
            'system:user',
            ['parent_key' => 'system', 'index' => 0],
            $this->actor,
            'req-catalog-page-back',
            '127.0.0.1',
            null,
        );
        $parent = self::$conn->fetchOne("SELECT parent_key FROM sand_system_menu_override WHERE menu_key = 'system:user'");
        self::assertTrue($parent === null || $parent === '');
        self::assertSame('system:user', self::firstChildKey(self::$kernel->menus->loadTree(null, null)['items'], 'system'));
    }

    public function testNewLinkAfterCatalogReorderStaysLast(): void
    {
        self::$kernel->menus->moveNode(
            'system:user',
            ['parent_key' => 'system', 'index' => 1],
            $this->actor,
            'req-new-after-reorder-move',
            '127.0.0.1',
            null,
        );
        $link = self::$kernel->menus->createLink(
            ['title' => '测新链接', 'url' => 'https://example.com/new', 'parent_key' => 'system'],
            $this->actor,
            'req-new-after-reorder-link',
            '127.0.0.1',
            null,
            null,
        );

        $tree = self::$kernel->menus->loadTree(null, null)['items'];
        foreach ($tree as $item) {
            if (OrgSql::str($item['key'] ?? null) !== 'system') {
                continue;
            }
            $children = $item['children'] ?? [];
            self::assertIsArray($children);
            $last = $children[count($children) - 1] ?? null;
            self::assertIsArray($last);
            self::assertSame($link['key'], OrgSql::str($last['key'] ?? null));
            return;
        }
        self::fail('未找到系统分组');
    }

    public function testRenameChecksBaseVersion(): void
    {
        $group = self::$kernel->menus->createGroup(
            ['title' => '测并发组'],
            $this->actor,
            'req-v1',
            '127.0.0.1',
            null,
            null,
        );
        $version = OrgSql::int(self::$kernel->menus->loadTree(null, null)['menu_version']);
        $this->assertGreaterThan(0, $version);

        $saved = self::$kernel->menus->updateNode(
            $group['key'],
            ['title' => '测并发组改', 'base_version' => $version],
            $this->actor,
            'req-v2',
            '127.0.0.1',
            null,
        );
        $this->assertSame($version + 1, $saved['menu_version']);

        try {
            self::$kernel->menus->updateNode(
                $group['key'],
                ['title' => '测并发再改', 'base_version' => $version],
                $this->actor,
                'req-v3',
                '127.0.0.1',
                null,
            );
            $this->fail('旧菜单版本保存应被拒绝');
        } catch (MenuException $error) {
            $this->assertSame(409, $error->status);
            $this->assertSame('STALE_VERSION', $error->errorCode);
        }
        $this->assertSame('测并发组改', OrgSql::str(self::$conn->fetchOne(
            'SELECT title FROM sand_system_menu_custom WHERE menu_key = ?',
            [$group['key']],
        )));
    }

    public function testInvalidUrlAndSystemDeleteAreNotSuccess(): void
    {
        try {
            self::$kernel->menus->createLink(
                ['title' => '坏链接', 'url' => 'javascript:alert(1)', 'parent_key' => 'system'],
                $this->actor,
                'req-m6',
                '127.0.0.1',
                null,
                null,
            );
            $this->fail('非法链接应被拒绝');
        } catch (MenuException $error) {
            $this->assertSame(422, $error->status);
            $this->assertNotSame(200, $error->status);
            $this->assertSame('MENU_URL_INVALID', $error->errorCode);
        }
        $this->assertSame(0, OrgSql::int(self::$conn->fetchOne(
            "SELECT COUNT(*) FROM sand_system_menu_custom WHERE title = '坏链接'",
        )));

        try {
            self::$kernel->menus->removeNode('system:user', $this->actor, 'req-m7', '127.0.0.1', null);
            $this->fail('系统菜单不能删除');
        } catch (MenuException $error) {
            $this->assertSame(409, $error->status);
            $this->assertNotSame(200, $error->status);
            $this->assertSame('MENU_LOCKED', $error->errorCode);
        }

        try {
            self::$kernel->menus->removeNode('missing-menu', $this->actor, 'req-m8', '127.0.0.1', null);
            $this->fail('不存在的菜单应是 404');
        } catch (MenuException $error) {
            $this->assertSame(404, $error->status);
        }
    }

    public function testSidebarAppliesRenameAndHide(): void
    {
        self::$kernel->menus->updateNode('system:announcement', ['title' => '测公告'], $this->actor, 'req-s1', '127.0.0.1', null);
        self::$kernel->menus->updateNode('system:plugin', ['visible' => false], $this->actor, 'req-s2', '127.0.0.1', null);

        $items = self::$kernel->menus->mergeSidebar(self::sidebarItems());
        $titles = self::sidebarTitles($items);
        $this->assertContains('测公告', $titles);
        $this->assertNotContains('公告管理', $titles);
        $this->assertNotContains('插件管理', $titles);
        $this->assertContains('用户管理', $titles);
    }

    public function testMovedPageDisappearsWithHiddenCustomGroupInSidebar(): void
    {
        $group = self::$kernel->menus->createGroup(
            ['title' => '测隐藏组'],
            $this->actor,
            'req-hidden-move-group',
            '127.0.0.1',
            null,
            null,
        );
        self::$kernel->menus->moveNode(
            'system:user',
            ['parent_key' => $group['key'], 'index' => 0],
            $this->actor,
            'req-hidden-move-page',
            '127.0.0.1',
            null,
        );
        self::$kernel->menus->updateNode(
            $group['key'],
            ['visible' => false],
            $this->actor,
            'req-hidden-move-hide',
            '127.0.0.1',
            null,
        );

        $titles = self::sidebarTitles(self::$kernel->menus->mergeSidebar(self::sidebarItems()));
        self::assertNotContains('用户管理', $titles);
    }

    public function testSharedMenuVersionLockSerializesEitherCommitOrder(): void
    {
        // 先完成一次普通菜单写，确保 menu.version 行存在；随后用两条真实连接验证
        // 同一行锁在两种提交顺序下都能串行化。集成矩阵分别在 PG 与 MySQL 跑本用例。
        $seed = self::$kernel->menus->createGroup(
            ['title' => '测锁种子'],
            $this->actor,
            'req-menu-lock-seed',
            '127.0.0.1',
            null,
            null,
        );
        self::$kernel->menus->removeNode($seed['key'], $this->actor, 'req-menu-lock-seed-delete', '127.0.0.1', null);

        $url = getenv('SAND_TEST_DB_URL');
        self::assertIsString($url);
        $other = DriverManager::getConnection(DatabaseUrlParser::parse($url));
        try {
            foreach ([true, false] as $mainFirst) {
                $winner = $mainFirst ? self::$conn : $other;
                $loser = $mainFirst ? $other : self::$conn;
                $winner->beginTransaction();
                self::lockMenuVersionRow($winner);
                $loser->beginTransaction();
                self::shortLockTimeout($loser);
                $blocked = false;
                try {
                    self::lockMenuVersionRow($loser);
                } catch (\Throwable) {
                    $blocked = true;
                }
                if ($loser->isTransactionActive()) {
                    $loser->rollBack();
                }
                $winner->commit();
                self::assertTrue($blocked, '并发第二条连接必须等第一条提交后才能拿到 menu.version 行锁');

                $loser->beginTransaction();
                self::lockMenuVersionRow($loser);
                $loser->commit();
            }
        } finally {
            if (self::$conn->isTransactionActive()) {
                self::$conn->rollBack();
            }
            if ($other->isTransactionActive()) {
                $other->rollBack();
            }
            $other->close();
        }
    }

    private static function lockMenuVersionRow(Connection $connection): void
    {
        $key = SqlDialect::fromConnection($connection)->identifier('key');
        $connection->executeStatement("UPDATE sand_system_setting SET value = value WHERE {$key} = 'menu.version'");
    }

    private static function shortLockTimeout(Connection $connection): void
    {
        if (SqlDialect::fromConnection($connection)->isMysql()) {
            $connection->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
            return;
        }
        $connection->executeStatement("SET LOCAL lock_timeout = '150ms'");
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<string>
     */
    private static function rootKeys(array $items): array
    {
        $keys = [];
        foreach ($items as $item) {
            $keys[] = OrgSql::str($item['key'] ?? null);
        }

        return $keys;
    }

    /** @param list<array<string, mixed>> $items */
    private static function firstChildKey(array $items, string $parentKey): string
    {
        foreach ($items as $item) {
            if (OrgSql::str($item['key'] ?? null) !== $parentKey) {
                continue;
            }
            $children = $item['children'] ?? [];
            if (!is_array($children) || $children === [] || !is_array($children[0])) {
                return '';
            }

            return OrgSql::str($children[0]['key'] ?? null);
        }

        return '';
    }

    /**
     * 与 MeController::items 同构的最小侧栏清单。
     *
     * @return list<array<string, mixed>>
     */
    private static function sidebarItems(): array
    {
        return [
            self::sidebarPage('home', '工作台', '/'),
            [
                'key' => 'system',
                'type' => 'group',
                'title' => '系统',
                'icon' => 'setting',
                'path' => null,
                'url' => null,
                'children' => [
                    self::sidebarPage('system:user', '用户管理', '/system/user'),
                    self::sidebarPage('system:announcement', '公告管理', '/data/notice'),
                    self::sidebarPage('system:plugin', '插件管理', '/system/plugins'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function sidebarPage(string $key, string $title, string $path): array
    {
        return ['key' => $key, 'type' => 'page', 'title' => $title, 'icon' => null, 'path' => $path, 'url' => null];
    }

    /**
     * @param array<mixed> $items
     *
     * @return list<string>
     */
    private static function sidebarTitles(array $items): array
    {
        $titles = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $titles[] = OrgSql::str($item['title'] ?? null);
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                foreach (self::sidebarTitles($children) as $childTitle) {
                    $titles[] = $childTitle;
                }
            }
        }

        return $titles;
    }

    private static function wipe(): void
    {
        self::$conn->executeStatement("DELETE FROM sand_system_menu_custom WHERE menu_key LIKE 'custom:%' OR title LIKE '测%' OR title LIKE '坏%'");
        self::$conn->executeStatement('DELETE FROM sand_system_menu_override');
        self::$conn->executeStatement("DELETE FROM sand_system_audit_log WHERE module = 'menu' AND actor_name = '测试账号'");
    }
}
