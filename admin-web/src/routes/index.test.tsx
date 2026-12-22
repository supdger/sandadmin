import { matchPath, type RouteObject } from 'react-router';
import { describe, expect, it } from 'vitest';

import type { MenuNode } from '@/api/v1/menus';
import { buildMenuTree } from '@/mocks/handlers/_v1data';

import { routes } from './index';

function collectRoutePatterns(items: RouteObject[]): string[] {
  return items.flatMap((route) => [
    ...(typeof route.path === 'string' ? [route.path] : []),
    ...collectRoutePatterns(route.children ?? []),
  ]);
}

function collectVisibleInternalPages(items: MenuNode[]): string[] {
  return items.flatMap((item) => [
    ...(item.visible !== false && item.type === 'page' && item.url?.startsWith('/') ? [item.url] : []),
    ...collectVisibleInternalPages(item.children ?? []),
  ]);
}

describe('host route table', () => {
  it('does not contain built-in AI pages or provider routes', () => {
    const patterns = collectRoutePatterns(routes);
    expect(patterns.some((path) => path === '/ai/workbench' || path === '/ai/knowledge' || path.startsWith('/system/ai/'))).toBe(false);
  });

  it('every visible internal mock menu entry lands on an existing route', () => {
    const patterns = collectRoutePatterns(routes);
    const menuPaths = collectVisibleInternalPages(buildMenuTree().items);
    const missing = menuPaths.filter((path) => !patterns.some((pattern) => matchPath(pattern, path)));
    expect(missing).toEqual([]);
  });
});
