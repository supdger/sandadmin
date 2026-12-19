import { describe, expect, it } from 'vitest';

import type { PermissionAction } from '@/api/v1/permissions';
import { togglePermissionCode } from './permissionMatrix';

const actions: PermissionAction[] = [
  { code: 'system:user:index', action: 'index', label: '查看' },
  { code: 'system:user:create', action: 'create', label: '新增' },
];

describe('togglePermissionCode', () => {
  it('adds the view action when the editor can grant it', () => {
    const next = togglePermissionCode(new Set(), actions[1], actions, [
      'system:user:index',
      'system:user:create',
    ]);

    expect(next.has('system:user:index')).toBe(true);
    expect(next.has('system:user:create')).toBe(true);
  });

  it('does not add an unowned view action', () => {
    const next = togglePermissionCode(new Set(), actions[1], actions, [
      'system:user:create',
    ]);

    expect(next.has('system:user:index')).toBe(false);
    expect(next.has('system:user:create')).toBe(true);
  });

  it('keeps the view link for unrestricted editors', () => {
    const next = togglePermissionCode(new Set(), actions[1], actions, '*');

    expect(next.has('system:user:index')).toBe(true);
    expect(next.has('system:user:create')).toBe(true);
  });
});
