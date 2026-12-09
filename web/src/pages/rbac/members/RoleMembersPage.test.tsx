import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { resetV1Mock } from '@/mocks/handlers/_v1data';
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

  it('选择用户加入角色时保留原角色并追加当前角色', async () => {
    const bodies: Array<{ role_ids?: string[] }> = [];
    server.use(
      http.put(`${base}/users/u-zhangsan/roles`, async ({ request }) => {
        bodies.push((await request.json()) as { role_ids?: string[] });
        return HttpResponse.json({ code: 'OK', message: '操作成功', data: {}, request_id: 'assign-1' });
      }),
    );
    renderPage();
    const user = userEvent.setup();

    expect(await screen.findByText('角色成员：运营专员')).toBeInTheDocument();
    const select = document.querySelector('.semi-select') as HTMLElement;
    await waitFor(() => expect(document.querySelector('.semi-select .semi-spin')).toBeNull());
    await user.click(select);
    await user.click(await screen.findByText('张三 · 后端组'));
    await user.click(screen.getByRole('button', { name: '加入角色' }));

    await waitFor(() => expect(bodies).toHaveLength(1));
    expect(bodies[0].role_ids).toEqual(['role-tech-lead', 'role-ops']);
  });

  it('没有角色权限查看权限时隐藏配置权限入口', async () => {
    mockPermissions(['system:role:index', 'system:user:index']);
    renderPage();

    expect(await screen.findByText('角色成员：运营专员')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '配置权限' })).toBeNull();
    expect(screen.queryByText('添加成员')).toBeNull();
    expect(screen.queryByText('搜索并选择用户')).toBeNull();
    expect(screen.queryByRole('button', { name: '加入角色' })).toBeNull();
    expect(await screen.findByText('王五')).toBeInTheDocument();
  });

  it('有成员变更权限时保留添加成员控件', async () => {
    mockPermissions(['system:role:index', 'system:user:index', 'system:user:assign-role']);
    renderPage();

    expect(await screen.findByText('角色成员：运营专员')).toBeInTheDocument();
    expect(screen.getByText('添加成员')).toBeInTheDocument();
    expect(screen.getByText('搜索并选择用户')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '加入角色' })).toBeDisabled();
  });
});
