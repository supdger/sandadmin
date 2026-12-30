<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Module\Menu;

use Doctrine\DBAL\Connection;
use Sandadmin\Contract\Generated\PermissionRegistry;
use Sandadmin\Infra\Db\SqlDialect;
use Sandadmin\Application\Error\ErrorText;
use Sandadmin\Domain\Plugin\PluginMenuEntry;
use Sandadmin\Application\Plugin\PluginManifestLoader;
use Sandadmin\Module\Org\OrgActor;
use Sandadmin\Module\Org\OrgAudit;
use Sandadmin\Module\Org\OrgIdempotency;
use Sandadmin\Module\Org\OrgSql;

/**
 * 菜单树 = 随包清单 ⊕ 覆盖层 ⊕ 自建分组/外链。
 * 清单不落库；自建写入 sand_system_menu_custom，改清单项写入 sand_system_menu_override。
 * 写入失败抛 MenuException，调用方按状态码返回，不能记成成功。
 */
final class MenuService
{
    private const TITLE_MAX = 6;
    private const URL_MAX = 2048;

    private readonly PluginManifestLoader $manifests;

    private ?SqlDialect $dialect = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly OrgAudit $audit,
        private readonly OrgIdempotency $keys,
        ?PluginManifestLoader $manifests = null,
    ) {
        $this->manifests = $manifests ?? PluginManifestLoader::atDefault();
    }

    private function dialect(): SqlDialect
    {
        return $this->dialect ??= SqlDialect::fromConnection($this->connection);
    }

    /**
     * @return array{menu_version: int, items: list<array<string, mixed>>}
     */
    public function loadTree(?string $keyword, ?string $source): array
    {
        $items = $this->assemble();

        return [
            'menu_version' => $this->version(),
            'items' => $this->filterNodes($items, $keyword ?? '', $source ?? ''),
        ];
    }

    /**
     * 侧栏 = 覆盖层生效后的清单 ⊕ 可见的自建节点。覆盖层把清单项改名、
     * 换图标、隐藏都在这里生效；自建节点的显隐在 attachCustom 里处理。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    public function mergeSidebar(array $items): array
    {
        $merged = $this->attachCustom($this->applyOverrides($items), true);
        $merged = $this->ensureRelocationTargets($merged);
        $merged = $this->relocateCatalogPages($merged);

        return $this->arrangeTree($this->pruneHidden($merged));
    }

    /**
     * 侧栏基础清单（/me/menus 的输入，未过覆盖层与自建节点）：
     * 系统目录 + installed 插件节点。插件 manifest 声明 menus 时按声明展开
     * 分组，未声明保持单自动页。声明 permission 且 actor 不满足的项不出
     * 现，permission 字段同时透传给前端守卫；actor 为空不做过滤。
     *
     * @return list<array<string, mixed>>
     */
    public function sidebarItems(?OrgActor $actor): array
    {
        // 侧栏基础项由契约 x-sidebar-menus 派生（PermissionRegistry::SIDEBAR）；
        // 宿主不内置业务插件目录，插件项只按 manifest 声明进入菜单。
        $systemChildren = [];
        foreach (PermissionRegistry::SIDEBAR as $menu) {
            $permission = $menu['key'] . ':index';
            if ($actor !== null && !$actor->can($permission)) {
                continue;
            }
            $node = self::sidebarPage($menu['key'], $menu['title'], $menu['icon'], $menu['path']);
            $node['permission'] = $permission;
            $systemChildren[] = $node;
        }
        foreach ($this->pluginItems($actor, false) as $node) {
            $systemChildren[] = $node;
        }
        $items = [self::sidebarPage('home', '工作台', 'home', '/')];
        if ($systemChildren !== []) {
            $system = $this->sidebarGroup('system', '系统', 'setting');
            $system['children'] = $systemChildren;
            $items[] = $system;
        }
        return $items;
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{key: string}
     */
    public function createGroup(array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?string $idempotencyKey): array
    {
        $title = $this->readTitle($body);
        $icon = $this->readIcon($body);

        $stored = $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'menu.group.create', $body, function () use ($title, $icon, $actor, $requestId, $ip, $device): array {
            $this->lockMenuVersion();
            $this->assertSiblingFree(null, $title, null);
            $key = 'custom:' . bin2hex(random_bytes(8));
            $this->connection->executeStatement(
                'INSERT INTO sand_system_menu_custom (menu_key, kind, title, icon, parent_key, url, sort, visible, created_by, updated_by)'
                . ' VALUES (:menu_key, \'group\', :title, :icon, NULL, NULL, :sort, true, :by, :by)',
                [
                    'menu_key' => $key,
                    'title' => $title,
                    'icon' => $icon,
                    'sort' => $this->nextSort(null),
                    'by' => $actor->writerId(),
                ],
            );
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'create', '添加了菜单分组' . $title, 'menu', $key, $title, $requestId, $ip, $device);

            return ['key' => $key];
        });

        return ['key' => $this->createdKey($stored)];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{key: string}
     */
    public function createLink(array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device, ?string $idempotencyKey): array
    {
        $title = $this->readTitle($body);
        $icon = $this->readIcon($body);
        $url = $this->readUrl($body);
        $parentKey = $this->textOrNull($body['parent_key'] ?? null);

        $stored = $this->keys->storeOnce($this->connection, $actor->userId, $idempotencyKey, 'menu.link.create', $body, function () use ($title, $icon, $url, $parentKey, $actor, $requestId, $ip, $device): array {
            $this->lockMenuVersion();
            $this->assertLinkParent($parentKey);
            $this->assertSiblingFree($parentKey, $title, null);
            $key = 'custom:' . bin2hex(random_bytes(8));
            $this->connection->executeStatement(
                'INSERT INTO sand_system_menu_custom (menu_key, kind, title, icon, parent_key, url, sort, visible, created_by, updated_by)'
                . ' VALUES (:menu_key, \'link\', :title, :icon, :parent_key, :url, :sort, true, :by, :by)',
                [
                    'menu_key' => $key,
                    'title' => $title,
                    'icon' => $icon,
                    'parent_key' => $parentKey,
                    'url' => $url,
                    'sort' => $this->nextSort($parentKey),
                    'by' => $actor->writerId(),
                ],
            );
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'create', '添加了外部链接' . $title, 'menu', $key, $title, $requestId, $ip, $device);

            return ['key' => $key];
        });

        return ['key' => $this->createdKey($stored)];
    }

    /**
     * @param array<string, mixed> $body
     *
     * @return array{menu_version: int}
     */
    public function updateNode(string $key, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $this->assertVersion($body);
        $custom = $this->customByKey($key);
        if ($custom !== null) {
            $this->updateCustom($key, $custom, $body, $actor, $requestId, $ip, $device);

            return ['menu_version' => $this->version()];
        }
        if (!$this->isCatalogKey($key)) {
            throw MenuException::notFound();
        }
        $this->updateOverride($key, $body, $actor, $requestId, $ip, $device);

        return ['menu_version' => $this->version()];
    }

    public function removeNode(string $key, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        $this->connection->transactional(function () use ($key, $actor, $requestId, $ip, $device): void {
            $this->lockMenuVersion();
            $custom = $this->customByKey($key);
            if ($custom === null) {
                if ($this->isCatalogKey($key)) {
                    throw MenuException::locked('系统菜单不能删除，只能隐藏');
                }
                throw MenuException::notFound();
            }
            // 只拦持锁后当前树里真实存在的子级；插件卸载后留下的 parent_key 覆盖是失效痕迹，
            // 不能把一个空分组变成永远删不掉。
            $found = $this->findTreeRow($this->assemble(), $key);
            $children = $found !== null && is_array($found['node']['children'] ?? null) ? $found['node']['children'] : [];
            if (count($children) > 0) {
                throw MenuException::invalid([], '先删掉或移走里面的菜单，再删这个分组');
            }
            $title = OrgSql::str($custom['title'] ?? null);
            $this->connection->executeStatement('DELETE FROM sand_system_menu_custom WHERE menu_key = ?', [$key]);
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'delete', '删除了菜单' . $title, 'menu', $key, $title, $requestId, $ip, $device);
        });
    }

    /**
     * @param array<string, mixed> $body
     */
    public function moveNode(string $key, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        $index = is_numeric($body['index'] ?? null) ? (int) $body['index'] : 0;
        if ($index < 0) {
            throw MenuException::invalid(['index' => ['排序位置不正确']]);
        }

        $this->connection->transactional(function () use ($key, $body, $index, $actor, $requestId, $ip, $device): void {
            // 所有结构写先抢同一把 menu.version 行锁，再重验客户端版本；
            // 然后才锁两张菜单小表并按同一快照算合并树。index 是取出移动项后的零起插入位置。
            $this->lockMenuVersion();
            $this->assertVersion($body);
            $customRows = $this->connection->fetchAllAssociative(
                'SELECT menu_key, kind, parent_key, sort FROM sand_system_menu_custom ORDER BY sort, menu_key FOR UPDATE',
            );
            $overrideRows = $this->connection->fetchAllAssociative(
                'SELECT menu_key, parent_key, sort FROM sand_system_menu_override FOR UPDATE',
            );
            $tree = $this->assemble();
            $found = $this->findTreeRow($tree, $key);
            if ($found === null) {
                throw MenuException::notFound();
            }
            if ($key === 'home') {
                throw MenuException::locked(ErrorText::detail('menu_home_locked'));
            }

            $customByKey = [];
            foreach ($customRows as $row) {
                $rowKey = OrgSql::str($row['menu_key'] ?? null);
                if ($rowKey !== '') {
                    $customByKey[$rowKey] = $row;
                }
            }
            $isCustom = array_key_exists($key, $customByKey);
            if (!$isCustom && !$this->isCatalogKey($key)) {
                throw MenuException::notFound();
            }
            $node = $found['node'];
            $type = $isCustom
                ? (OrgSql::str($customByKey[$key]['kind'] ?? null) === 'group' ? 'group' : 'link')
                : OrgSql::str($node['type'] ?? null);
            $oldParentKey = $found['parent_key'];
            $parentKey = array_key_exists('parent_key', $body) ? $this->textOrNull($body['parent_key']) : $oldParentKey;

            if ($parentKey === null && $index === 0) {
                throw MenuException::invalid(['index' => [ErrorText::detail('menu_home_locked')]]);
            }
            if ($type === 'group') {
                if ($oldParentKey !== null) {
                    throw MenuException::locked(ErrorText::detail('menu_nested_group_locked'));
                }
                if ($parentKey !== null) {
                    throw MenuException::tooDeep();
                }
            } elseif ($parentKey === null) {
                throw MenuException::invalid(['parent_key' => [ErrorText::detail('menu_page_needs_group')]]);
            }
            if ($parentKey !== null) {
                if ($parentKey === $key) {
                    throw MenuException::invalid(['parent_key' => [ErrorText::detail('menu_move_into_self')]]);
                }
                $target = $this->findTreeRow($tree, $parentKey);
                if ($target === null || OrgSql::str($target['node']['type'] ?? null) !== 'group') {
                    throw MenuException::invalid(['parent_key' => [ErrorText::detail('menu_parent_group_required')]]);
                }
                // 编辑器只维护前两层；更里面的插件分组不能作为落点，否则页面会从编辑器里消失。
                if ($target['parent_key'] !== null) {
                    throw MenuException::invalid(['parent_key' => [ErrorText::detail('menu_parent_top_group_required')]]);
                }
            }

            $defaults = $this->treeParentMap($this->assembleCatalog());
            if ($parentKey !== $oldParentKey) {
                $oldSiblings = $this->withoutTreeNode($this->siblingNodes($tree, $oldParentKey), $key);
                $this->writeSiblingOrder($oldSiblings, $oldParentKey, $customByKey, $overrideRows, $defaults, $actor);
            }

            $siblings = $this->withoutTreeNode($this->siblingNodes($tree, $parentKey), $key);
            $position = min($index, count($siblings));
            array_splice($siblings, $position, 0, [$node]);
            $this->writeSiblingOrder($siblings, $parentKey, $customByKey, $overrideRows, $defaults, $actor);

            $title = OrgSql::str($node['title'] ?? null);
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'update', '调整了菜单' . $title . '的位置', 'menu', $key, $title, $requestId, $ip, $device);
        });
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, string|null> $parents
     *
     * @return array<string, string|null>
     */
    private function treeParentMap(array $items, ?string $parentKey = null, array $parents = []): array
    {
        foreach ($items as $item) {
            $key = OrgSql::str($item['key'] ?? null);
            if ($key === '') {
                continue;
            }
            $parents[$key] = $parentKey;
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $parents = $this->treeParentMap($this->stringRows($children), $key, $parents);
            }
        }

        return $parents;
    }

    /**
     * @param list<array<string, mixed>> $tree
     *
     * @return list<array<string, mixed>>
     */
    private function siblingNodes(array $tree, ?string $parentKey): array
    {
        if ($parentKey === null) {
            return $tree;
        }
        $parent = $this->findTreeRow($tree, $parentKey);
        if ($parent === null) {
            return [];
        }
        $children = $parent['node']['children'] ?? null;

        return is_array($children) ? $this->stringRows($children) : [];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function withoutTreeNode(array $items, string $key): array
    {
        $kept = [];
        foreach ($items as $item) {
            if (OrgSql::str($item['key'] ?? null) !== $key) {
                $kept[] = $item;
            }
        }

        return $kept;
    }

    /**
     * 把同一级菜单重排成连续序号。清单项写覆盖表，自建项写自建表；
     * 只有真正变化的行才更新，避免一次排序把整棵树的修改人全部改掉。
     *
     * @param list<array<string, mixed>> $siblings
     * @param array<string, array<string, mixed>> $customByKey
     * @param list<array<string, mixed>> $overrideRows
     * @param array<string, string|null> $defaults
     */
    private function writeSiblingOrder(array $siblings, ?string $parentKey, array $customByKey, array $overrideRows, array $defaults, OrgActor $actor): void
    {
        $overrideByKey = [];
        foreach ($overrideRows as $row) {
            $key = OrgSql::str($row['menu_key'] ?? null);
            if ($key !== '') {
                $overrideByKey[$key] = $row;
            }
        }
        foreach ($siblings as $position => $node) {
            $key = OrgSql::str($node['key'] ?? null);
            if ($key === '') {
                continue;
            }
            $sort = $position + 1;
            if (array_key_exists($key, $customByKey)) {
                $row = $customByKey[$key];
                if ($this->textOrNull($row['parent_key'] ?? null) === $parentKey && OrgSql::int($row['sort'] ?? null) === $sort) {
                    continue;
                }
                $this->connection->executeStatement(
                    'UPDATE sand_system_menu_custom SET parent_key = :parent_key, sort = :sort, updated_by = :by, update_time = CURRENT_TIMESTAMP WHERE menu_key = :menu_key',
                    [
                        'parent_key' => $parentKey,
                        'sort' => $sort,
                        'by' => $actor->writerId(),
                        'menu_key' => $key,
                    ],
                );
                continue;
            }

            $defaultParent = $defaults[$key] ?? $parentKey;
            $overrideParent = $parentKey === $defaultParent ? null : $parentKey;
            $existing = $overrideByKey[$key] ?? null;
            if (is_array($existing)
                && $this->textOrNull($existing['parent_key'] ?? null) === $overrideParent
                && ($existing['sort'] ?? null) !== null
                && OrgSql::int($existing['sort']) === $sort) {
                continue;
            }
            $this->connection->executeStatement(
                'INSERT INTO sand_system_menu_override (menu_key, parent_key, sort) VALUES (:menu_key, :parent_key, :sort)'
                . ' ' . $this->dialect()->upsertClause(
                    ['menu_key'],
                    ['parent_key' => null, 'sort' => null, 'update_time' => 'CURRENT_TIMESTAMP'],
                ),
                [
                    'menu_key' => $key,
                    'parent_key' => $overrideParent,
                    'sort' => $sort,
                ],
            );
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    public function setVisible(string $key, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        if (!array_key_exists('visible', $body)) {
            throw MenuException::invalid(['visible' => ['请选择显示还是隐藏']]);
        }
        $this->updateNode($key, ['visible' => $body['visible'], 'base_version' => $body['base_version'] ?? null], $actor, $requestId, $ip, $device);
    }

    /**
     * @return array{menu_version: int}
     */
    public function resetTree(OrgActor $actor, string $requestId, ?string $ip, ?string $device): array
    {
        $this->connection->transactional(function () use ($actor, $requestId, $ip, $device): void {
            $this->connection->executeStatement('DELETE FROM sand_system_menu_custom');
            $this->connection->executeStatement('DELETE FROM sand_system_menu_override');
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'update', '恢复了菜单默认', 'menu', 'menu', '菜单', $requestId, $ip, $device);
        });

        return ['menu_version' => $this->version()];
    }

    /**
     * @param array<string, mixed> $custom
     * @param array<string, mixed> $body
     */
    private function updateCustom(string $key, array $custom, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        $title = array_key_exists('title', $body) ? $this->readTitle($body) : OrgSql::str($custom['title'] ?? null);
        $icon = array_key_exists('icon', $body) ? $this->readIcon($body) : $this->textOrNull($custom['icon'] ?? null);
        $visible = array_key_exists('visible', $body) ? $this->readVisible($body) : $this->isOn($custom['visible'] ?? true);
        if ($title !== OrgSql::str($custom['title'] ?? null)) {
            $this->assertSiblingFree($this->textOrNull($custom['parent_key'] ?? null), $title, $key);
        }
        $this->connection->transactional(function () use ($key, $title, $icon, $visible, $actor, $requestId, $ip, $device): void {
            $this->connection->executeStatement(
                'UPDATE sand_system_menu_custom SET title = :title, icon = :icon, visible = :visible, updated_by = :by, update_time = CURRENT_TIMESTAMP WHERE menu_key = :menu_key',
                [
                    'title' => $title,
                    'icon' => $icon,
                    'visible' => (int) $this->dialect()->booleanValue($visible),
                    'by' => $actor->writerId(),
                    'menu_key' => $key,
                ],
            );
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'update', '保存了菜单' . $title, 'menu', $key, $title, $requestId, $ip, $device);
        });
    }

    /** @param array<string, mixed> $body */
    private function updateOverride(string $key, array $body, OrgActor $actor, string $requestId, ?string $ip, ?string $device): void
    {
        $current = $this->overrideByKey($key);
        $catalog = $this->catalogTitle($key);
        $title = array_key_exists('title', $body) ? $this->readTitle($body) : ($this->textOrNull($current['title'] ?? null) ?? $catalog);
        $icon = array_key_exists('icon', $body) ? $this->readIcon($body) : $this->textOrNull($current['icon'] ?? null);
        $visible = array_key_exists('visible', $body) ? $this->readVisible($body) : ($current === [] ? true : $this->isOn($current['visible'] ?? true));
        if ($title === '') {
            throw MenuException::invalid(['title' => ['请填写名称']]);
        }
        $this->connection->transactional(function () use ($key, $title, $icon, $visible, $actor, $requestId, $ip, $device): void {
            $dialect = $this->dialect();
            $this->connection->executeStatement(
                'INSERT INTO sand_system_menu_override (menu_key, title, icon, visible) VALUES (:menu_key, :title, :icon, :visible)'
                . ' ' . $dialect->upsertClause(
                    ['menu_key'],
                    ['title' => null, 'icon' => null, 'visible' => null, 'update_time' => 'CURRENT_TIMESTAMP'],
                ),
                [
                    'menu_key' => $key,
                    'title' => $title,
                    'icon' => $icon,
                    'visible' => (int) $dialect->booleanValue($visible),
                ],
            );
            $this->bumpVersion();
            $this->audit->record($actor, 'menu', 'update', '保存了菜单' . $title, 'menu', $key, $title, $requestId, $ip, $device);
        });
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function assemble(): array
    {
        $merged = $this->attachCustom($this->applyOverrides($this->catalogItems()), false);
        $merged = $this->relocateCatalogPages($merged);

        return $this->arrangeTree($merged);
    }

    /**
     * 未加覆盖层与自建节点的随包树，用来判断清单节点的默认上级。
     *
     * @return list<array<string, mixed>>
     */
    private function assembleCatalog(): array
    {
        return $this->catalogItems();
    }

    /**
     * 目录树同一份侧栏契约派生，与 sidebarItems 保持同序同集。
     *
     * @return list<array<string, mixed>>
     */
    private function catalogItems(): array
    {
        $home = $this->catalogNode('home', 'page', '工作台', 'home', '/');
        $systemChildren = [];
        foreach (PermissionRegistry::SIDEBAR as $menu) {
            $systemChildren[] = $this->catalogNode($menu['key'], 'page', $menu['title'], $menu['icon'], $menu['path']);
        }
        foreach ($this->pluginItems(null, true) as $node) {
            $systemChildren[] = $node;
        }
        $system = $this->catalogNode('system', 'group', '系统', 'setting', null);
        $system['children'] = $systemChildren;

        return [$home, $system];
    }

    /**
     * 先挂没有上级的分组，再挂外链。否则外链的键排序靠前时，上级还没进树，链接会掉到根上。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function attachCustom(array $items, bool $sidebar): array
    {
        $roots = [];
        $nested = [];
        foreach ($this->customRows() as $row) {
            if ($this->textOrNull($row['parent_key'] ?? null) === null) {
                $roots[] = $row;
            } else {
                $nested[] = $row;
            }
        }
        $items = $this->placeRows($items, $roots, $sidebar);
        $items = $this->placeRows($items, $nested, $sidebar);

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function placeRows(array $items, array $rows, bool $sidebar): array
    {
        foreach ($rows as $row) {
            $node = $sidebar ? $this->sidebarNode($row) : $this->customNode($row);
            $parentKey = $this->textOrNull($row['parent_key'] ?? null);
            if ($parentKey === null) {
                $items[] = $node;
                continue;
            }
            $placed = $this->pushChild($items, $parentKey, $node);
            $items = $placed['items'];
            if (!$placed['placed']) {
                $items[] = $node;
            }
        }

        return $items;
    }

    /**
     * 侧栏输入会按权限删掉没有默认子级的清单分组；如果已有页面被移进这种
     * 分组，先把这个第一层分组补回来，重定位才有目标。只补第一层，嵌套
     * 插件分组本来就不是合法落点。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function ensureRelocationTargets(array $items): array
    {
        $catalog = $this->applyOverrides($this->catalogItems());
        foreach ($this->overrideRows() as $row) {
            $key = OrgSql::str($row['menu_key'] ?? null);
            $parentKey = $this->textOrNull($row['parent_key'] ?? null);
            if ($key === '' || $parentKey === null) {
                continue;
            }
            if ($this->findTreeRow($items, $key) === null || $this->findTreeRow($items, $parentKey) !== null) {
                continue;
            }
            $target = $this->findTreeRow($catalog, $parentKey);
            if ($target === null
                || $target['parent_key'] !== null
                || OrgSql::str($target['node']['type'] ?? null) !== 'group') {
                continue;
            }
            $node = $target['node'];
            $icon = $this->textOrNull($node['icon'] ?? null) ?? 'setting';
            $group = $this->sidebarGroup($parentKey, OrgSql::str($node['title'] ?? null), $icon);
            if (array_key_exists('visible', $node)) {
                $group['visible'] = $node['visible'];
            }
            $items = $this->insertRootNode($items, $group);
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $node
     *
     * @return list<array<string, mixed>>
     */
    private function insertRootNode(array $items, array $node): array
    {
        $orders = [];
        foreach ($this->catalogItems() as $index => $item) {
            $orders[OrgSql::str($item['key'] ?? null)] = $index;
        }
        $nodeOrder = $orders[OrgSql::str($node['key'] ?? null)] ?? PHP_INT_MAX;
        foreach ($items as $index => $item) {
            $itemOrder = $orders[OrgSql::str($item['key'] ?? null)] ?? PHP_INT_MAX;
            if ($itemOrder > $nodeOrder) {
                array_splice($items, $index, 0, [$node]);

                return $items;
            }
        }
        $items[] = $node;

        return $items;
    }

    /**
     * 清单页面被拖到其他分组后，parent_key 存在覆盖表里。这里只搬没有子级的
     * page；group 不允许进分组，所以不会形成循环。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function relocateCatalogPages(array $items): array
    {
        $moves = [];
        foreach ($this->overrideRows() as $row) {
            $key = OrgSql::str($row['menu_key'] ?? null);
            $parentKey = $this->textOrNull($row['parent_key'] ?? null);
            if ($key !== '' && $parentKey !== null) {
                $moves[$key] = $parentKey;
            }
        }
        foreach ($moves as $key => $parentKey) {
            $found = $this->findTreeRow($items, $key);
            $target = $this->findTreeRow($items, $parentKey);
            if ($found === null || $target === null) {
                continue;
            }
            $node = $found['node'];
            if (OrgSql::str($node['type'] ?? null) !== 'page' || OrgSql::str($target['node']['type'] ?? null) !== 'group') {
                continue;
            }
            if ($found['parent_key'] === $parentKey) {
                continue;
            }
            $pulled = $this->pullTreeNode($items, $key);
            if ($pulled['node'] === null) {
                continue;
            }
            $placed = $this->pushChild($pulled['items'], $parentKey, $pulled['node']);
            $items = $placed['placed'] ? $placed['items'] : $items;
        }

        return $items;
    }

    /**
     * 只有发生过跨清单/自建混排的分组，才用库里的连续序号重排；
     * 没动过的分组保持随包顺序，自建节点仍按既有相对顺序挂在后面。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function arrangeTree(array $items): array
    {
        $customSorts = [];
        foreach ($this->customRows() as $row) {
            $key = OrgSql::str($row['menu_key'] ?? null);
            if ($key !== '') {
                $customSorts[$key] = OrgSql::int($row['sort'] ?? null);
            }
        }
        $overrideSorts = [];
        foreach ($this->overrideRows() as $row) {
            $key = OrgSql::str($row['menu_key'] ?? null);
            if ($key !== '' && $row['sort'] !== null) {
                $overrideSorts[$key] = OrgSql::int($row['sort']);
            }
        }

        return $this->arrangeList($items, $customSorts, $overrideSorts);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, int> $customSorts
     * @param array<string, int> $overrideSorts
     *
     * @return list<array<string, mixed>>
     */
    private function arrangeList(array $items, array $customSorts, array $overrideSorts): array
    {
        $hasMergedOrder = false;
        foreach ($items as $item) {
            $key = OrgSql::str($item['key'] ?? null);
            if (!array_key_exists($key, $customSorts) && array_key_exists($key, $overrideSorts)) {
                $hasMergedOrder = true;
                break;
            }
        }
        if ($hasMergedOrder) {
            $positions = [];
            foreach ($items as $index => $item) {
                $positions[OrgSql::str($item['key'] ?? null)] = $index;
            }
            usort($items, static function (array $left, array $right) use ($customSorts, $overrideSorts, $positions): int {
                $leftKey = OrgSql::str($left['key'] ?? null);
                $rightKey = OrgSql::str($right['key'] ?? null);
                $leftSort = $customSorts[$leftKey] ?? $overrideSorts[$leftKey] ?? (1000000 + ($positions[$leftKey] ?? 0));
                $rightSort = $customSorts[$rightKey] ?? $overrideSorts[$rightKey] ?? (1000000 + ($positions[$rightKey] ?? 0));
                if ($leftSort === $rightSort) {
                    return ($positions[$leftKey] ?? 0) <=> ($positions[$rightKey] ?? 0);
                }

                return $leftSort <=> $rightSort;
            });
        }
        foreach ($items as $index => $item) {
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $item['children'] = $this->arrangeList($this->stringRows($children), $customSorts, $overrideSorts);
                $items[$index] = $item;
            }
        }

        return $items;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array{node: array<string, mixed>, parent_key: string|null, index: int}|null
     */
    private function findTreeRow(array $items, string $key, ?string $parentKey = null): ?array
    {
        foreach ($items as $index => $item) {
            if (OrgSql::str($item['key'] ?? null) === $key) {
                return ['node' => $item, 'parent_key' => $parentKey, 'index' => $index];
            }
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $found = $this->findTreeRow($this->stringRows($children), $key, OrgSql::str($item['key'] ?? null));
                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array{items: list<array<string, mixed>>, node: array<string, mixed>|null}
     */
    private function pullTreeNode(array $items, string $key): array
    {
        foreach ($items as $index => $item) {
            if (OrgSql::str($item['key'] ?? null) === $key) {
                unset($items[$index]);

                return ['items' => array_values($items), 'node' => $item];
            }
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $pulled = $this->pullTreeNode($this->stringRows($children), $key);
                if ($pulled['node'] !== null) {
                    $item['children'] = $pulled['items'];
                    $items[$index] = $item;

                    return ['items' => $items, 'node' => $pulled['node']];
                }
            }
        }

        return ['items' => $items, 'node' => null];
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function applyOverrides(array $items): array
    {
        $overrides = [];
        foreach ($this->overrideRows() as $row) {
            $key = OrgSql::str($row['menu_key'] ?? null);
            if ($key !== '') {
                $overrides[$key] = $row;
            }
        }
        if ($overrides === []) {
            return $items;
        }

        return $this->paintOverrides($items, $overrides);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, array<string, mixed>> $overrides
     *
     * @return list<array<string, mixed>>
     */
    private function paintOverrides(array $items, array $overrides): array
    {
        $painted = [];
        foreach ($items as $item) {
            $key = OrgSql::str($item['key'] ?? null);
            if (isset($overrides[$key])) {
                $row = $overrides[$key];
                $title = $this->textOrNull($row['title'] ?? null);
                $icon = array_key_exists('icon', $row) ? $this->textOrNull($row['icon']) : null;
                if ($title !== null) {
                    $item['title'] = $title;
                }
                if (array_key_exists('icon', $row) && $row['icon'] !== null) {
                    $item['icon'] = $icon;
                }
                if ($row['visible'] !== null) {
                    $item['visible'] = $this->isOn($row['visible']);
                }
            }
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $item['children'] = $this->paintOverrides($this->stringRows($children), $overrides);
            }
            $painted[] = $item;
        }

        return $painted;
    }

    /**
     * 被覆盖层隐藏的节点连同子级一起摘掉，visible 键不进侧栏响应。
     *
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function pruneHidden(array $items): array
    {
        $kept = [];
        foreach ($items as $item) {
            if (array_key_exists('visible', $item) && !$this->isOn($item['visible'])) {
                continue;
            }
            unset($item['visible']);
            $children = $item['children'] ?? null;
            if (is_array($children)) {
                $item['children'] = $this->pruneHidden($this->stringRows($children));
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return list<array<string, mixed>>
     */
    private function filterNodes(array $items, string $keyword, string $source): array
    {
        if ($keyword === '' && $source === '') {
            return $items;
        }
        $kept = [];
        foreach ($items as $item) {
            $children = $item['children'] ?? null;
            $nested = is_array($children) ? $this->filterNodes($this->stringRows($children), $keyword, $source) : [];
            $title = OrgSql::str($item['title'] ?? null);
            $kind = '';
            $sourceNode = $item['source'] ?? null;
            if (is_array($sourceNode)) {
                $kind = OrgSql::str($sourceNode['kind'] ?? null);
            }
            $selfMatch = ($keyword === '' || mb_stripos($title, $keyword) !== false) && ($source === '' || $kind === $source);
            if (!$selfMatch && $nested === []) {
                continue;
            }
            if (is_array($children)) {
                $item['children'] = $nested;
            }
            $kept[] = $item;
        }

        return $kept;
    }

    /**
     * @param list<array<string, mixed>> $items
     * @param array<string, mixed> $node
     *
     * @return array{items: list<array<string, mixed>>, placed: bool}
     */
    private function pushChild(array $items, string $parentKey, array $node): array
    {
        $next = [];
        $placed = false;
        foreach ($items as $item) {
            if (OrgSql::str($item['key'] ?? null) === $parentKey) {
                $children = $item['children'] ?? [];
                $childRows = is_array($children) ? $this->stringRows($children) : [];
                $childRows[] = $node;
                $item['children'] = $childRows;
                $placed = true;
            } elseif (!$placed) {
                $children = $item['children'] ?? null;
                if (is_array($children)) {
                    $nested = $this->pushChild($this->stringRows($children), $parentKey, $node);
                    $item['children'] = $nested['items'];
                    if ($nested['placed']) {
                        $placed = true;
                    }
                }
            }
            $next[] = $item;
        }

        return ['items' => $next, 'placed' => $placed];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function customNode(array $row): array
    {
        $kind = OrgSql::str($row['kind'] ?? null);
        $node = [
            'key' => OrgSql::str($row['menu_key'] ?? null),
            'type' => $kind === 'group' ? 'group' : 'link',
            'title' => OrgSql::str($row['title'] ?? null),
            'original_title' => null,
            'icon' => $this->textOrNull($row['icon'] ?? null),
            'source' => ['kind' => 'custom', 'plugin_label' => null],
            'visible' => $this->isOn($row['visible'] ?? true),
            'locked' => ['move' => false, 'hide' => false],
            'new_until' => null,
            'rename_suggested' => false,
            'url' => $this->textOrNull($row['url'] ?? null),
        ];
        if ($kind === 'group') {
            $node['children'] = [];
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function sidebarNode(array $row): array
    {
        $kind = OrgSql::str($row['kind'] ?? null);
        $node = [
            'key' => OrgSql::str($row['menu_key'] ?? null),
            'type' => $kind === 'group' ? 'group' : 'link',
            'title' => OrgSql::str($row['title'] ?? null),
            'icon' => $this->textOrNull($row['icon'] ?? null),
            'path' => null,
            'url' => $this->textOrNull($row['url'] ?? null),
            'visible' => $this->isOn($row['visible'] ?? true),
        ];
        if ($kind === 'group') {
            $node['children'] = [];
        }

        return $node;
    }

    /** @return array<string, mixed> */
    private function catalogNode(string $key, string $type, string $title, string $icon, ?string $path): array
    {
        $node = [
            'key' => $key,
            'type' => $type,
            'title' => $title,
            'original_title' => $title,
            'icon' => $icon,
            'path' => $path,
            'source' => ['kind' => 'system', 'plugin_label' => null],
            'visible' => true,
            'locked' => ['move' => $key === 'home', 'hide' => false],
            'new_until' => null,
            'rename_suggested' => false,
            'url' => null,
        ];
        if ($type === 'group') {
            $node['children'] = [];
        }

        return $node;
    }

    /**
     * installed 插件节点清单。manifest 有 menus 声明 → 展开成分组；
     * 无声明（含清单缺失或不合法）→ 保持单自动页。
     *
     * @return list<array<string, mixed>>
     */
    private function pluginItems(?OrgActor $actor, bool $catalog): array
    {
        $nodes = [];
        foreach ($this->installedPlugins() as [$code, $name]) {
            $manifest = $this->manifests->load($code);
            if (!$manifest->declaresMenus()) {
                $nodes[] = $this->pluginPage($code, $name, $catalog);
                continue;
            }
            $children = $this->declaredItems($code, 'plugin:' . $code, $manifest->menus, $actor, $catalog);
            if (!$catalog && $children === []) {
                continue;
            }
            $group = $catalog
                ? $this->catalogNode('plugin:' . $code, 'group', $name, 'plugin', null)
                : $this->sidebarGroup('plugin:' . $code, $name, 'plugin');
            $group['plugin'] = $code;
            $group['children'] = $children;
            if ($catalog) {
                $group['source'] = ['kind' => 'plugin', 'plugin_label' => $name];
            }
            $nodes[] = $group;
        }

        return $nodes;
    }

    /**
     * 声明菜单项 → 节点树。permission 不满足 actor 的项连同空分组一起摘掉（侧栏）。
     *
     * @param list<PluginMenuEntry> $entries
     *
     * @return list<array<string, mixed>>
     */
    private function declaredItems(string $code, string $parentKey, array $entries, ?OrgActor $actor, bool $catalog): array
    {
        $sorted = $entries;
        usort($sorted, static fn (PluginMenuEntry $a, PluginMenuEntry $b): int => $a->sort <=> $b->sort);
        $nodes = [];
        foreach ($sorted as $entry) {
            if ($entry->permission !== null && $actor !== null && !$actor->can($entry->permission)) {
                continue;
            }
            $key = $parentKey . ':' . $entry->key;
            if ($entry->children !== []) {
                $children = $this->declaredItems($code, $key, $entry->children, $actor, $catalog);
                if (!$catalog && $children === []) {
                    continue;
                }
                $node = $catalog
                    ? $this->catalogNode($key, 'group', $entry->title, $entry->icon ?? 'plugin', null)
                    : $this->sidebarGroup($key, $entry->title, $entry->icon ?? 'plugin');
                $node['children'] = $children;
            } else {
                $node = $catalog
                    ? $this->catalogNode($key, 'page', $entry->title, $entry->icon ?? 'plugin', $entry->path)
                    : self::sidebarPage($key, $entry->title, $entry->icon, $entry->path);
            }
            if ($catalog) {
                $node['source'] = ['kind' => 'plugin', 'plugin_label' => null];
            }
            $node['plugin'] = $code;
            if ($entry->titleKey !== null) {
                $node['title_key'] = $entry->titleKey;
            }
            if ($entry->permission !== null) {
                $node['permission'] = $entry->permission;
            }
            $nodes[] = $node;
        }

        return $nodes;
    }

    /** @return array<string, mixed> */
    private function pluginPage(string $code, string $name, bool $catalog): array
    {
        if ($catalog) {
            $page = $this->catalogNode('plugin:' . $code, 'page', $name, 'plugin', '/plugin/' . $code);
            $page['source'] = ['kind' => 'plugin', 'plugin_label' => $name];
        } else {
            $page = self::sidebarPage('plugin:' . $code, $name, 'plugin', '/plugin/' . $code);
        }
        $page['plugin'] = $code;

        return $page;
    }

    /** @return array<string, mixed> */
    private static function sidebarPage(string $key, string $title, ?string $icon, string $path): array
    {
        return ['key' => $key, 'type' => 'page', 'title' => $title, 'icon' => $icon, 'path' => $path, 'url' => null];
    }

    /** @return array<string, mixed> */
    private function sidebarGroup(string $key, string $title, string $icon): array
    {
        return ['key' => $key, 'type' => 'group', 'title' => $title, 'icon' => $icon, 'path' => null, 'url' => null, 'children' => []];
    }

    /** @return list<array{0: string, 1: string}> */
    private function installedPlugins(): array
    {
        try {
            $rows = $this->connection->fetchAllAssociative(
                'SELECT code, name FROM sand_system_plugin WHERE state IN (\'enabled\', \'installed\') ORDER BY name',
            );
        } catch (\Throwable) {
            return [];
        }
        $plugins = [];
        foreach ($rows as $row) {
            $code = $row['code'] ?? null;
            $name = $row['name'] ?? null;
            if (!is_string($code) || !is_string($name) || $code === '') {
                continue;
            }
            $plugins[] = [$code, $name];
        }

        return $plugins;
    }

    /** @return list<array<string, mixed>> */
    private function customRows(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT menu_key, kind, title, icon, parent_key, url, sort, visible FROM sand_system_menu_custom ORDER BY sort, menu_key',
        );
    }

    /** @return list<array<string, mixed>> */
    private function overrideRows(): array
    {
        return $this->connection->fetchAllAssociative(
            'SELECT menu_key, title, icon, parent_key, sort, visible FROM sand_system_menu_override',
        );
    }

    /** @return array<string, mixed>|null */
    private function customByKey(string $key): ?array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT menu_key, kind, title, icon, parent_key, url, sort, visible FROM sand_system_menu_custom WHERE menu_key = ?',
            [$key],
        );

        return $row === false ? null : $row;
    }

    /** @return array<string, mixed> */
    private function overrideByKey(string $key): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT menu_key, title, icon, visible FROM sand_system_menu_override WHERE menu_key = ?',
            [$key],
        );

        return $row === false ? [] : $row;
    }

    private function isCatalogKey(string $key): bool
    {
        if ($key === 'home' || $key === 'system' || str_starts_with($key, 'system:') || str_starts_with($key, 'plugin:')) {
            return true;
        }

        return false;
    }

    private function catalogTitle(string $key): string
    {
        foreach ($this->assemble() as $item) {
            $found = $this->titleOf($item, $key);
            if ($found !== null) {
                return $found;
            }
        }

        return $key;
    }

    /** @param array<string, mixed> $item */
    private function titleOf(array $item, string $key): ?string
    {
        if (OrgSql::str($item['key'] ?? null) === $key) {
            $original = $this->textOrNull($item['original_title'] ?? null);

            return $original ?? OrgSql::str($item['title'] ?? null);
        }
        $children = $item['children'] ?? null;
        if (!is_array($children)) {
            return null;
        }
        foreach ($this->stringRows($children) as $child) {
            $found = $this->titleOf($child, $key);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    private function assertLinkParent(?string $parentKey): void
    {
        if ($parentKey === null || $parentKey === '') {
            throw MenuException::invalid(['parent_key' => ['请选择分组']]);
        }
        if ($this->isGroupKey($parentKey)) {
            return;
        }
        throw MenuException::invalid(['parent_key' => ['上级必须是分组']]);
    }

    private function isGroupKey(string $key): bool
    {
        if ($key === 'system') {
            return true;
        }
        $row = $this->customByKey($key);

        return $row !== null && OrgSql::str($row['kind'] ?? null) === 'group';
    }

    private function assertSiblingFree(?string $parentKey, string $title, ?string $exceptKey): void
    {
        foreach ($this->assemble() as $item) {
            if ($this->nameTaken($item, $parentKey, $title, $exceptKey, null)) {
                throw MenuException::invalid(['title' => ['这个名称已经有了，请换一个']]);
            }
        }
    }

    /**
     * @param array<string, mixed> $item
     */
    private function nameTaken(array $item, ?string $parentKey, string $title, ?string $exceptKey, ?string $seenParent): bool
    {
        $key = OrgSql::str($item['key'] ?? null);
        if ($seenParent === $parentKey && $key !== $exceptKey && OrgSql::str($item['title'] ?? null) === $title) {
            return true;
        }
        $children = $item['children'] ?? null;
        if (!is_array($children)) {
            return false;
        }
        foreach ($this->stringRows($children) as $child) {
            if ($this->nameTaken($child, $parentKey, $title, $exceptKey, $key)) {
                return true;
            }
        }

        return false;
    }

    private function nextSort(?string $parentKey): int
    {
        if ($parentKey === null) {
            $raw = $this->connection->fetchOne('SELECT COALESCE(MAX(sort), 0) FROM sand_system_menu_custom WHERE parent_key IS NULL');
        } else {
            $raw = $this->connection->fetchOne('SELECT COALESCE(MAX(sort), 0) FROM sand_system_menu_custom WHERE parent_key = ?', [$parentKey]);
        }
        // 清单项重排后序号在覆盖表；新自建项必须排到两边已有序号之后，
        // 否则会插进已经保存好的内置菜单顺序。覆盖表序号只是上限，跨分组偏大不影响显示。
        $overrideRaw = $this->connection->fetchOne('SELECT COALESCE(MAX(sort), 0) FROM sand_system_menu_override');

        return max(OrgSql::int($raw), OrgSql::int($overrideRaw)) + 1;
    }

    /** @param array<string, mixed> $stored */
    private function createdKey(array $stored): string
    {
        $key = $stored['key'] ?? null;
        if (!is_string($key) || $key === '') {
            throw MenuException::invalid([], '菜单没有写进去');
        }

        return $key;
    }

    /** @param array<string, mixed> $body */
    private function readTitle(array $body): string
    {
        $raw = $body['title'] ?? null;
        $title = is_string($raw) ? trim($raw) : '';
        if ($title === '') {
            throw MenuException::invalid(['title' => ['请填写名称']]);
        }
        if (mb_strlen($title) > self::TITLE_MAX) {
            throw MenuException::invalid(['title' => ['名称最多 6 个字']]);
        }

        return $title;
    }

    /** @param array<string, mixed> $body */
    private function readIcon(array $body): ?string
    {
        if (!array_key_exists('icon', $body) || $body['icon'] === null || $body['icon'] === '') {
            return null;
        }
        $icon = $body['icon'];
        if (!is_string($icon)) {
            throw MenuException::invalid(['icon' => ['图标不正确']]);
        }
        $icon = trim($icon);
        if (mb_strlen($icon) > 64) {
            throw MenuException::invalid(['icon' => ['图标名称太长了']]);
        }

        return $icon === '' ? null : $icon;
    }

    /** @param array<string, mixed> $body */
    private function readVisible(array $body): bool
    {
        $value = $body['visible'] ?? null;
        if ($value === true || $value === 1 || $value === '1' || $value === 'true') {
            return true;
        }
        if ($value === false || $value === 0 || $value === '0' || $value === 'false') {
            return false;
        }
        throw MenuException::invalid(['visible' => ['请选择显示还是隐藏']]);
    }

    /** @param array<string, mixed> $body */
    private function readUrl(array $body): string
    {
        $raw = $body['url'] ?? null;
        $url = is_string($raw) ? trim($raw) : '';
        if ($url === '' || preg_match('#^https?://#i', $url) !== 1 || str_contains($url, ' ') || mb_strlen($url) > self::URL_MAX) {
            throw MenuException::badUrl();
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw MenuException::badUrl();
        }

        return $url;
    }

    /** @param array<string, mixed> $body */
    private function assertVersion(array $body): void
    {
        if (!array_key_exists('base_version', $body) || $body['base_version'] === null || $body['base_version'] === '') {
            return;
        }
        $given = $body['base_version'];
        if (!is_numeric($given) || (int) $given !== $this->version()) {
            throw MenuException::stale();
        }
    }

    private function version(): int
    {
        // key 是 MySQL 保留字，列引用必须按方言加引号
        $raw = $this->connection->fetchOne(
            "SELECT value FROM sand_system_setting WHERE " . $this->dialect()->identifier('key') . " = 'menu.version'",
        );
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw)) {
            $trimmed = trim($raw, " \t\n\r\"");
            if (is_numeric($trimmed)) {
                return (int) $trimmed;
            }
        }

        return 1;
    }

    /**
     * 菜单结构写共用的单行事务锁。只在缺行时补 menu.version，再用
     * SELECT FOR UPDATE 持锁到事务结束；创建、移动、删除都先走这里，检查与写入因而串行。
     */
    private function lockMenuVersion(): void
    {
        $current = (string) $this->version();
        $dialect = $this->dialect();
        $this->connection->executeStatement(
            'INSERT INTO sand_system_setting (' . $dialect->identifier('key') . ", value, group_code) VALUES ('menu.version', "
            . $dialect->jsonParameter(':value') . ", 'basic')"
            . ' ' . $dialect->upsertNothingClause(['key']),
            ['value' => $current],
        );
        $this->connection->fetchOne(
            'SELECT value FROM sand_system_setting WHERE ' . $dialect->identifier('key') . " = 'menu.version' FOR UPDATE",
        );
    }

    private function bumpVersion(): void
    {
        $next = $this->version() + 1;
        $dialect = $this->dialect();
        $this->connection->executeStatement(
            'INSERT INTO sand_system_setting (' . $dialect->identifier('key') . ", value, group_code) VALUES ('menu.version', "
            . $dialect->jsonParameter(':value') . ", 'basic')"
            . ' ' . $dialect->upsertClause(['key'], ['value' => null, 'update_time' => 'CURRENT_TIMESTAMP']),
            ['value' => (string) $next],
        );
    }

    private function isOn(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 't' || $value === 'true';
    }

    private function textOrNull(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $text = trim($value);

        return $text === '' ? null : $text;
    }

    /**
     * @param array<mixed> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function stringRows(array $rows): array
    {
        $clean = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $item = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $item[$key] = $value;
                }
            }
            $clean[] = $item;
        }

        return $clean;
    }
}
