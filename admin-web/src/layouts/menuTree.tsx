import type { ReactNode } from 'react';

import type { NavItems } from '@douyinfe/semi-ui/lib/es/navigation';

import type { MyMenuNode } from '@/api/v1/me';
import { SvgIcon } from '@/components/SvgIcon';
import i18n from '@/i18n/i18n';

/**
 * v1 `/me/menus` returns an already-nested tree of MyMenuNode
 * (group = 容器不可点 / page = 站内 path / link = 外链 url)。
 * 这组帮助函数只做查找与 Nav 结构转换，不再做扁平组装。
 */

/** Path of the currently active menu node and all its ancestors, root first. */
export function findMenuChain(menus: MyMenuNode[], pathname: string): MyMenuNode[] {
  for (const item of menus) {
    if (item.type === 'page' && item.path === pathname) {
      return [item];
    }
    if (item.children) {
      const sub = findMenuChain(item.children, pathname);
      if (sub.length > 0) {
        return [item, ...sub];
      }
    }
  }
  return [];
}

// 图标名来自接口载荷，渲染走 SvgIcon 查本地注册表——未知名
// 由注册表兜底，菜单不会因为脏数据丢图标。
function menuIcon(item: MyMenuNode, depth: number): ReactNode {
  // 子项一律不带图标。内置页只有少数几项有图标时，侧栏会把它们看成分组。
  if (depth > 0) {
    return undefined;
  }
  return <SvgIcon name={item.icon} />;
}

/**
 * 菜单显示标题：节点带 plugin + title_key 时按 `plugin-<code>` 命名空间
 * 翻译（词条由插件前端注册），否则用后端下发的 title 兜底。
 */
export function resolveMenuTitle(item: MyMenuNode): string {
  if (item.plugin && item.title_key) {
    return i18n.t(item.title_key, {
      ns: `plugin-${item.plugin}`,
      defaultValue: item.title,
    });
  }
  return item.title;
}

/** MyMenuNode 树 → Semi Nav items；group/link 用 key 做标识，page 用 path。 */
export function toNavItems(menus: MyMenuNode[], depth = 0): NavItems {
  return menus.map((item) => {
    const icon = menuIcon(item, depth);
    if (item.children && item.children.length > 0) {
      return {
        itemKey: item.key,
        text: resolveMenuTitle(item),
        icon,
        items: toNavItems(item.children, depth + 1),
      };
    }
    const target = item.type === 'link' ? item.url : item.path;
    return { itemKey: target ?? item.key, text: resolveMenuTitle(item), icon };
  });
}

// 后端当前把部分系统入口先下发再靠页面 403 拦截；这里按同一权限码兜底隐藏，
// 避免管理员看到一堆点进去没有权限的入口。插件菜单权限规则由插件宿主控制，不猜。
const SYSTEM_MENU_PERMISSIONS: Record<string, string> = {
  'system:user': 'system:user:index',
  'system:dept': 'system:dept:index',
  'system:post': 'system:post:index',
  'system:role': 'system:role:index',
  'system:menu': 'system:menu:index',
  'system:dict': 'system:dict:index',
  'system:announcement': 'system:announcement:index',
  'system:file': 'system:file:index',
  'system:task': 'system:task:index',
  'system:plugin': 'system:plugin:index',
  'system:update': 'system:update:index',
};

// 登录后即可用的宿主页面没有单独查看权限码。
const UNGATED_HOST_MENU_KEYS = new Set(['home', 'preferences']);

function menuVisible(item: MyMenuNode, permissions: Set<string>): boolean {
  const required = SYSTEM_MENU_PERMISSIONS[item.key];
  if (required !== undefined) {
    return permissions.has(required) || permissions.has('*');
  }
  if (
    item.type !== 'page' ||
    UNGATED_HOST_MENU_KEYS.has(item.key) ||
    item.plugin ||
    item.key.startsWith('plugin:') ||
    item.key.startsWith('custom:')
  ) {
    return true;
  }
  // 宿主页面菜单采用 fail-closed：后端过渡态若仍下发已不属于宿主的
  // 页面 key，前端不能因为不认识就放行成一个必然 404 的入口。
  return false;
}

/** 递归隐藏没有权限的系统菜单；空分组一并去掉。 */
export function filterMenuTree(
  menus: MyMenuNode[],
  permissionCodes: readonly string[] | undefined,
): MyMenuNode[] {
  if (permissionCodes === undefined) {
    return menus;
  }
  const permissions = new Set(permissionCodes);
  const walk = (items: MyMenuNode[]): MyMenuNode[] =>
    items.flatMap((item) => {
      if (!menuVisible(item, permissions)) {
        return [];
      }
      const children = item.children ? walk(item.children) : undefined;
      if (item.type === 'group' && (!children || children.length === 0)) {
        return [];
      }
      return [{ ...item, children }];
    });
  return walk(menus);
}
