import { describe, expect, it } from 'vitest';

import type { MenuNode } from '@/api/v1/menus';
import { resolveDropMove } from './menuTree';

function node(key: string, type: MenuNode['type'], children?: MenuNode[]): MenuNode {
  return {
    key,
    type,
    title: key,
    visible: true,
    ...(children ? { children } : {}),
  };
}

describe('resolveDropMove', () => {
  it('rejects dropping a page into a nested plugin group', () => {
    const items = [
      node('system', 'group', [
        node('plugin:demo', 'group', [node('plugin:demo:home', 'page')]),
        node('system:user', 'page'),
      ]),
    ];

    expect(resolveDropMove({
      items,
      dragKey: 'system:user',
      targetKey: 'plugin:demo',
      zone: 'into',
    })).toEqual({ ok: false, reason: 'depth' });
  });

  it('still allows dropping a page into a first-level group', () => {
    const items = [
      node('system', 'group', [node('system:user', 'page')]),
      node('custom:docs', 'group', []),
    ];

    expect(resolveDropMove({
      items,
      dragKey: 'system:user',
      targetKey: 'custom:docs',
      zone: 'into',
    })).toEqual({ ok: true, parent_key: 'custom:docs', index: 0 });
  });
});
