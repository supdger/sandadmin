import type { NavItems } from '@douyinfe/semi-ui/lib/es/navigation';
import { describe, expect, it } from 'vitest';

import type { MyMenuNode } from '@/api/v1/me';
// 插件词条在注册表初始化时写入 plugin-<code> 命名空间，这里靠副作用引入。
import '@/plugins/registry';

import { filterMenuTree, resolveMenuTitle, toNavItems } from './menuTree';

const pluginPage: MyMenuNode = {
  key: 'plugin:sand-hello:home',
  type: 'page',
  title: '插件首页',
  icon: null,
  path: '/plugin/sand-hello',
  url: null,
  title_key: 'menu.home',
  plugin: 'sand-hello',
};

function page(key: string, path: string, permission?: string): MyMenuNode {
  return {
    key,
    type: 'page',
    title: key,
    icon: null,
    path,
    url: null,
    permission,
  };
}

describe('resolveMenuTitle', () => {
  it('translates plugin titles through the plugin-<code> namespace', () => {
    expect(resolveMenuTitle(pluginPage)).toBe('你好插件');
  });

  it('falls back to title when plugin or title_key is missing', () => {
    expect(resolveMenuTitle({ ...pluginPage, plugin: null })).toBe('插件首页');
    expect(resolveMenuTitle({ ...pluginPage, title_key: null })).toBe('插件首页');
  });

  it('falls back to title when the plugin namespace is not registered', () => {
    expect(resolveMenuTitle({ ...pluginPage, plugin: 'ghost' })).toBe('插件首页');
  });
});

describe('filterMenuTree', () => {
  it('按节点携带的查看权限隐藏系统菜单', () => {
    const group: MyMenuNode = {
      key: 'system',
      type: 'group',
      title: '系统',
      icon: 'setting',
      path: null,
      url: null,
      children: [
        page('system:user', '/system/user', 'system:user:index'),
        page('system:role', '/system/role', 'system:role:index'),
        page('system:login-log', '/system/logs/login', 'system:login-log:index'),
      ],
    };

    const filtered = filterMenuTree([group], ['system:user:index', 'system:login-log:index']);
    expect(filtered[0]?.children?.map((item) => item.key)).toEqual(['system:user', 'system:login-log']);
    expect(filterMenuTree([group], ['*'])[0]?.children).toHaveLength(3);
    expect(filterMenuTree([group], [])).toEqual([]);
  });

  it('不猜插件菜单权限，未知插件入口原样保留', () => {
    const filtered = filterMenuTree([pluginPage], []);
    expect(filtered).toHaveLength(1);
    expect(filtered[0]?.key).toBe('plugin:sand-hello:home');
  });

  it('对已不属于宿主的页面菜单 fail-closed，避免空权限或 * 放行出死链', () => {
    const legacyGroup: MyMenuNode = {
      key: 'legacy',
      type: 'group',
      title: '旧分组',
      icon: 'star',
      path: null,
      url: null,
      children: [
        page('legacy:conversation', '/legacy/workbench'),
        page('legacy:provider', '/system/legacy/providers'),
        page('legacy:removed', '/legacy/removed'),
      ],
    };

    expect(filterMenuTree([legacyGroup], ['*'])).toEqual([]);
    expect(
      filterMenuTree(
        [page('home', '/'), page('preferences', '/preferences'), page('legacy:knowledge', '/legacy/knowledge')],
        [],
      ),
    ).toEqual([expect.objectContaining({ key: 'home' }), expect.objectContaining({ key: 'preferences' })]);
  });
});

describe('toNavItems', () => {
  it('translates plugin titles and keeps group nesting', () => {
    const group: MyMenuNode = {
      key: 'plugin:sand-hello',
      type: 'group',
      title: '你好插件',
      icon: 'star',
      path: null,
      url: null,
      children: [pluginPage],
    };
    const items = toNavItems([group]) as Array<{ text?: unknown; items?: NavItems }>;
    expect(items[0]?.text).toBe('你好插件');
    expect((items[0]?.items?.[0] as { text?: unknown })?.text).toBe('你好插件');
  });

  it('keeps the backend title for nodes without plugin metadata', () => {
    const plain: MyMenuNode = {
      key: 'home',
      type: 'page',
      title: '工作台',
      icon: 'home',
      path: '/',
      url: null,
    };
    const items = toNavItems([plain]) as Array<{ text?: unknown }>;
    expect(items[0]?.text).toBe('工作台');
  });
});
