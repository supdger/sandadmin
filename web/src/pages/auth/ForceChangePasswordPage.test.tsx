import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { http } from 'msw';
import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, getToken, setToken } from '@/lib/authToken';
import { __authMock } from '@/mocks/handlers/auth';
import { okV1, v1Base } from '@/mocks/handlers/_v1';
import { server } from '@/mocks/server';
import ForceChangePasswordPage from './ForceChangePasswordPage';

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  const router = createMemoryRouter(
    [
      { path: '/force-change-password', element: <ForceChangePasswordPage /> },
      { path: '/login', element: <div>登录页占位</div> },
      { path: '/', element: <div>工作台占位</div> },
    ],
    { initialEntries: ['/force-change-password'] },
  );
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return router;
}

function mockCookiePasswordSession() {
  server.use(
    http.get(`${v1Base}/me`, () =>
      okV1({
        id: 'u-force',
        username: 'force-user',
        nickname: '强制改密用户',
        avatar: null,
        avatar_file_id: null,
        phone: '13800000009',
        email: null,
        status: 'enabled',
        is_admin: false,
        is_super: false,
        must_change_password: true,
        permissions: [],
        dept_id: 'dept-root',
        dept_name: '沙盒网络',
        post_id: null,
        post_name: null,
        role_ids: [],
        role_names: [],
        last_login_time: null,
        create_time: '2026-01-01 00:00:00',
      }),
    ),
    http.get(`${v1Base}/auth/password-policy`, () =>
      okV1({
        tier: 'normal',
        min_length: 8,
        require_letter: true,
        require_digit: true,
        forbid_weak: true,
        forbid_same_as_username: true,
        forbid_same_as_previous: 3,
        rotation_enabled: false,
        expire_days: 90,
        password_expired: false,
      }),
    ),
  );
}

describe('ForceChangePasswordPage', () => {
  beforeEach(() => {
    clearToken();
    __authMock.reset();
  });

  it('redirects to /login when the session is invalid', async () => {
    const router = renderPage();
    await waitFor(
      () => {
        expect(router.state.location.pathname).toBe('/login');
      },
      { timeout: 3000 },
    );
  });

  it('renders the form for a cookie-only session without a legacy token', async () => {
    mockCookiePasswordSession();
    renderPage();

    expect(await screen.findByText('新密码需要满足：')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '确认修改' })).toBeInTheDocument();
    expect(getToken()).toBeNull();
    expect(screen.queryByText('登录页占位')).not.toBeInTheDocument();
  });

  it('lists the password policy in plain language', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('至少 10 个字符')).toBeInTheDocument();
    expect(screen.getByText('至少包含一个字母')).toBeInTheDocument();
    expect(screen.getByText('至少包含一个数字')).toBeInTheDocument();
  });

  it('rejects a weak new password before submitting', async () => {
    setToken('mock-admin-token');
    renderPage();
    await screen.findByText('新密码需要满足：');

    const user = userEvent.setup();
    await user.type(screen.getByPlaceholderText('请输入当前密码'), 'Admin@123456');
    await user.type(screen.getByPlaceholderText('请输入新密码'), 'short');
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'short');
    await user.click(screen.getByRole('button', { name: '确认修改' }));

    await waitFor(() => {
      expect(screen.getAllByText('至少 10 个字符').length).toBeGreaterThan(1);
    });
    // The rejected field gets the error border, not just a hint line.
    await waitFor(() => {
      expect(
        screen.getByPlaceholderText('请输入新密码').closest('.semi-input-wrapper'),
      ).toHaveClass('semi-input-wrapper-error');
    });
    expect(getToken()).toBe('mock-admin-token');
  });

  it('clears the legacy token and returns home after a successful change', async () => {
    setToken('mock-admin-token');
    const router = renderPage();
    await screen.findByText('新密码需要满足：');

    const user = userEvent.setup();
    await user.type(screen.getByPlaceholderText('请输入当前密码'), 'Admin@123456');
    await user.type(screen.getByPlaceholderText('请输入新密码'), 'NewPass@2026');
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'NewPass@2026');
    await user.click(screen.getByRole('button', { name: '确认修改' }));

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/');
    });
    expect(getToken()).toBeNull();
  });

  it('shows the backend message when the current password is wrong', async () => {
    setToken('mock-admin-token');
    renderPage();
    await screen.findByText('新密码需要满足：');

    const user = userEvent.setup();
    await user.type(screen.getByPlaceholderText('请输入当前密码'), 'wrong-old');
    await user.type(screen.getByPlaceholderText('请输入新密码'), 'NewPass@2026');
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'NewPass@2026');
    await user.click(screen.getByRole('button', { name: '确认修改' }));

    expect((await screen.findAllByText('当前密码不对，请再输一遍')).length).toBeGreaterThan(0);
    expect(getToken()).toBe('mock-admin-token');
  });
});
