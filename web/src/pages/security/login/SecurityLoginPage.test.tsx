import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import { clearToken, getToken, setToken } from '@/lib/authToken';
import { getCurrentOrgId, setCurrentOrgId } from '@/lib/orgContext';
import { ok } from '@/mocks/handlers/_shared';
import { __authMock, MOCK_PASSWORD } from '@/mocks/handlers/auth';
import { server } from '@/mocks/server';
import { getTabsState, openTab, resetTabs } from '@/stores/tabs';
import SecurityLoginPage from './SecurityLoginPage';

function renderLogin() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const router = createMemoryRouter(
    [
      { path: '/login', element: <SecurityLoginPage /> },
      { path: '/', element: <div>首页占位</div> },
    ],
    { initialEntries: ['/login'] },
  );
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return { router, queryClient };
}

describe('SecurityLoginPage', () => {
  beforeEach(() => {
    clearToken();
    setCurrentOrgId(null);
    resetTabs();
    __authMock.reset();
    __authMock.setDevLoginAvailable(false);
  });

  it('收到 MFA 挑战后输入动态码并携票据完成登录', async () => {
    const bodies: Array<Record<string, unknown>> = [];
    server.use(
      http.post(`${env.apiBaseUrl}/auth/login`, async ({ request }) => {
        const body = (await request.json()) as Record<string, unknown>;
        bodies.push(body);
        if (body.second_factor_code !== '654321') {
          return ok({
            must_change_password: false,
            mfa_required: true,
            mfa_ticket: 'ticket-1',
            available_methods: ['totp'],
          });
        }
        return ok({ access_token: 'mfa-access-token', must_change_password: false });
      }),
    );
    const { router } = renderLogin();
    const user = userEvent.setup();

    await user.type(await screen.findByPlaceholderText('请输入用户名'), 'admin');
    await user.type(screen.getByPlaceholderText('请输入密码'), MOCK_PASSWORD);
    await user.click(screen.getByRole('button', { name: '登录' }));

    expect(await screen.findByText('这个账号已开启双因素验证，请输入验证器验证码；验证器不可用时输入恢复码。')).toBeInTheDocument();
    expect(getToken()).toBeNull();
    expect(router.state.location.pathname).toBe('/login');

    await user.type(screen.getByPlaceholderText('请输入验证码或恢复码'), '654321');
    await user.click(screen.getByRole('button', { name: '登录' }));

    await waitFor(() => expect(router.state.location.pathname).toBe('/'));
    expect(getToken()).toBe('mfa-access-token');
    expect(bodies).toHaveLength(2);
    expect(bodies[1]).toMatchObject({ mfa_ticket: 'ticket-1', second_factor_code: '654321' });
  });

  it('换账号登录成功后清空旧账号缓存、组织上下文和工作标签', async () => {
    server.use(
      http.post(`${env.apiBaseUrl}/auth/login`, () =>
        ok({ access_token: 'new-account-token', must_change_password: false }),
      ),
    );
    setToken('old-account-token');
    setCurrentOrgId('org-old');
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });
    const { router, queryClient } = renderLogin();
    queryClient.setQueryData(['me', 'stale'], { permissions: ['*'] });
    queryClient.setQueryData(['v1', 'users'], { items: [{ id: 'u-old' }] });
    const user = userEvent.setup();

    await user.type(await screen.findByPlaceholderText('请输入用户名'), 'viewer');
    await user.type(screen.getByPlaceholderText('请输入密码'), MOCK_PASSWORD);
    await user.click(screen.getByRole('button', { name: '登录' }));

    await waitFor(() => expect(router.state.location.pathname).toBe('/'));
    expect(getToken()).toBe('new-account-token');
    expect(getCurrentOrgId()).toBeNull();
    expect(queryClient.getQueryData(['me', 'stale'])).toBeUndefined();
    expect(queryClient.getQueryData(['v1', 'users'])).toBeUndefined();
    expect(getTabsState().tabs).toEqual([]);
    expect(getTabsState().activeKey).toBeNull();
  });
});
