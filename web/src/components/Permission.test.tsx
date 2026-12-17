import type { ReactNode } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';

import { resolveMeQueryKey } from '@/hooks/useMe';
import { Permission, PermissionBlock } from './Permission';

function userWithPermissions(permissions: string[]) {
  return {
    id: 'u-1',
    username: 'viewer',
    nickname: '查看者',
    avatar: null,
    avatar_file_id: null,
    phone: '',
    email: null,
    status: 'enabled' as const,
    is_admin: false,
    is_super: false,
    must_change_password: false,
    permissions,
    dept_id: 'dept-root',
    dept_name: null,
    post_id: null,
    post_name: null,
    role_ids: [],
    role_names: [],
    last_login_time: null,
    create_time: '2026-01-01T00:00:00Z',
  };
}

function renderWithPermissions(permissions: string[], children: ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  client.setQueryData(resolveMeQueryKey(), userWithPermissions(permissions));
  function wrap({ children: nested }: { children: ReactNode }) {
    return <QueryClientProvider client={client}>{nested}</QueryClientProvider>;
  }
  return render(children, { wrapper: wrap });
}

describe('Permission', () => {
  it('无权限按钮默认隐藏', () => {
    renderWithPermissions(
      [],
      <Permission code="system:role:delete">
        <button type="button">删除角色</button>
      </Permission>,
    );

    expect(screen.queryByText('删除角色')).not.toBeInTheDocument();
  });

  it('有权限时渲染按钮，区块无权限时可显示说明', () => {
    renderWithPermissions(
      ['system:role:delete'],
      <>
        <Permission code="system:role:delete">
          <button type="button">删除角色</button>
        </Permission>
        <PermissionBlock code="system:role:permission:update" showDenied>
          <div>授权区域</div>
        </PermissionBlock>
      </>,
    );

    expect(screen.getByText('删除角色')).toBeInTheDocument();
    expect(screen.getByText('你还没有权限查看这个区域')).toBeInTheDocument();
    expect(screen.queryByText('授权区域')).not.toBeInTheDocument();
  });
});
