import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import * as usersApi from '@/api/v1/users';
import { clearToken, setToken } from '@/lib/authToken';
import { bumpAuthzVersion, mockUsers, resetV1Mock } from '@/mocks/handlers/_v1data';
import { server } from '@/mocks/server';
import { RoleMembersPage } from './RoleMembersPage';

const base = `${env.apiBaseUrl}/admin/v1`;

function mockPermissions(permissions: string[]) {
  server.use(
    http.get(`${base}/me`, () =>
      HttpResponse.json({
        code: 'OK',
        data: {
          id: 'u-readonly',
          username: 'readonly',
          nickname: '只读用户',
          avatar: null,
          avatar_file_id: null,
          phone: '',
          email: null,
          status: 'enabled',
          is_admin: false,
          is_super: false,
          must_change_password: false,
          permissions,
          dept_id: 'dept-ops',
          dept_name: '运营部',
          post_id: null,
          post_name: null,
          role_ids: [],
          role_names: [],
          last_login_time: null,
          create_time: '2026-01-01T00:00:00Z',
        },
        request_id: 'me-readonly',
      }),
    ),
  );
}

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const router = createMemoryRouter(
    [{ path: '/system/role/:roleId/members', element: <RoleMembersPage /> }],
    { initialEntries: ['/system/role/role-ops/members'] },
  );
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
}

describe('RoleMembersPage', () => {
  beforeEach(() => {
    resetV1Mock();
    clearToken();
    setToken('mock-admin-token');
  });

  afterEach(() => {
    resetV1Mock();
    clearToken();
  });

  it('只读展示成员，并提供明确的并发安全说明', async () => {
    renderPage();

    expect(await screen.findByText('角色成员：运营专员')).toBeInTheDocument();
    expect(screen.getByText(/本页暂时只读/)).toBeInTheDocument();
    expect(await screen.findByText('王五')).toBeInTheDocument();
    expect(screen.queryByRole('columnheader', { name: '操作' })).toBeNull();
    expect(screen.queryByText('添加成员')).toBeNull();
    expect(screen.queryByRole('button', { name: '加入角色' })).toBeNull();
    expect(screen.queryByRole('button', { name: '移除' })).toBeNull();
  });

  it('没有角色权限查看权限时隐藏配置权限入口', async () => {
    mockPermissions(['system:role:index', 'system:user:index']);
    renderPage();

    expect(await screen.findByText('角色成员：运营专员')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '配置权限' })).toBeNull();
    expect(await screen.findByText('王五')).toBeInTheDocument();
  });

  it('即使有成员变更权限也不提供任何覆盖写入口', async () => {
    mockPermissions(['system:role:index', 'system:user:index', 'system:user:assign-role']);
    renderPage();

    expect(await screen.findByText('角色成员：运营专员')).toBeInTheDocument();
    expect(screen.queryByText('添加成员')).toBeNull();
    expect(screen.queryByText('搜索并选择用户')).toBeNull();
    expect(screen.queryByRole('button', { name: '加入角色' })).toBeNull();
    expect(screen.queryByRole('button', { name: '移除' })).toBeNull();
    expect('assignUserRoles' in usersApi).toBe(false);
  });

  it('两位管理员基于同一快照先后撤权时，只读页不发送第二次覆盖写', async () => {
    const member = mockUsers.find((user) => user.id === 'u-wangwu');
    expect(member).toBeDefined();
    if (!member) {
      throw new Error('mock 缺少 u-wangwu');
    }
    member.role_ids = ['role-ops', 'role-admin'];
    member.role_names = ['运营专员', '系统管理员'];
    const roleWrites: string[][] = [];
    server.use(
      http.put(`${base}/users/:userId/roles`, async ({ request, params }) => {
        const body = (await request.json()) as { role_ids?: string[] };
        const target = mockUsers.find((user) => user.id === params.userId);
        if (!target) {
          return HttpResponse.json({ code: 'USER_NOT_FOUND', message: '要操作的用户不存在或已被删除', request_id: 'missing-user' }, { status: 404 });
        }
        target.role_ids = body.role_ids ?? [];
        roleWrites.push([...target.role_ids]);
        bumpAuthzVersion();
        return HttpResponse.json({ code: 'OK', message: '操作成功', data: {}, request_id: 'role-write' });
      }),
    );

    renderPage();
    expect(await screen.findByText('王五')).toBeInTheDocument();

    const firstAdminResponse = await fetch(`${base}/users/u-wangwu/roles`, {
      method: 'PUT',
      headers: {
        Authorization: 'Bearer mock-admin-token',
        'Content-Type': 'application/json',
        [env.csrfHeaderName]: env.csrfHeaderValue,
      },
      body: JSON.stringify({ role_ids: ['role-ops'] }),
    });

    expect(firstAdminResponse.ok).toBe(true);
    expect(roleWrites).toEqual([['role-ops']]);
    expect(screen.queryByRole('button', { name: '移除' })).toBeNull();
    expect(screen.queryByRole('button', { name: '加入角色' })).toBeNull();

    await waitFor(() => expect(roleWrites).toHaveLength(1));
    expect(member.role_ids).toEqual(['role-ops']);
    expect(member.role_ids).not.toContain('role-admin');
  });
});
