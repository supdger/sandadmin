import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, getToken } from '@/lib/authToken';
import { fail } from '@/mocks/handlers/_shared';
import { __authMock } from '@/mocks/handlers/auth';
import { server } from '@/mocks/server';
import LoginPage from './LoginPage';

function renderLogin(entry = '/login') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  const router = createMemoryRouter(
    [
      { path: '/login', element: <LoginPage /> },
      { path: '/', element: <div>首页占位</div> },
      { path: '/force-change-password', element: <div>强制改密页</div> },
    ],
    { initialEntries: [entry] },
  );
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return router;
}

async function submitLogin(username: string, password: string) {
  const user = userEvent.setup();
  await user.clear(await screen.findByPlaceholderText('请输入用户名'));
  await user.type(screen.getByPlaceholderText('请输入用户名'), username);
  await user.clear(screen.getByPlaceholderText('请输入密码'));
  await user.type(screen.getByPlaceholderText('请输入密码'), password);
  await user.click(screen.getByRole('button', { name: '登录' }));
}

describe('LoginPage', () => {
  beforeEach(() => {
    clearToken();
    __authMock.reset();
    // 默认关闭开发入口，以下用例验证正式环境的标准账号密码体验。
    __authMock.setDevLoginAvailable(false);
  });

  it('shows validation messages when submitting an empty form', async () => {
    renderLogin();
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: '登录' }));

    expect(await screen.findAllByText('请输入用户名')).not.toHaveLength(0);
    expect(await screen.findAllByText('请输入密码')).not.toHaveLength(0);
  });

  it('uses a cookie session and navigates home on a successful login', async () => {
    const router = renderLogin();
    await submitLogin('admin', 'Admin@123456');

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/');
    });
    expect(getToken()).toBeNull();
  });

  it('shows the backend message on a wrong password', async () => {
    renderLogin();
    await submitLogin('admin', 'wrong-pass');

    expect(await screen.findByText('用户名或密码不正确')).toBeInTheDocument();
    expect(getToken()).toBeNull();
  });

  it('shows a readable backend 5xx message and a retry action', async () => {
    server.use(
      http.post('/api/admin/v1/auth/login', () =>
        HttpResponse.json(
          { code: 'DEPENDENCY_UNAVAILABLE', message: '数据库连接失败，请稍后重试', request_id: 'r-login' },
          { status: 503 },
        ),
      ),
    );
    renderLogin();
    await submitLogin('admin', 'Admin@123456');

    expect(await screen.findByText('数据库连接失败，请稍后重试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });

  it('shows the captcha after three failed attempts', async () => {
    renderLogin();
    await submitLogin('admin', 'bad-1');
    await screen.findByText('用户名或密码不正确');
    await submitLogin('admin', 'bad-2');
    await submitLogin('admin', 'bad-3');

    expect(await screen.findByTestId('captcha-image')).toBeInTheDocument();
  });

  it('logs in after solving the captcha', async () => {
    const router = renderLogin();
    await submitLogin('admin', 'bad-1');
    await submitLogin('admin', 'bad-2');
    await submitLogin('admin', 'bad-3');

    const image = await screen.findByTestId('captcha-image');
    const captchaId = image.getAttribute('data-captcha-id') as string;
    const centers = __authMock.captchaCenters(captchaId);
    expect(centers).not.toBeNull();

    const box = screen.getByTestId('captcha-box');
    for (let i = 0; i < 3; i += 1) {
      fireEvent.click(box, {
        clientX: (centers as number[])[i * 2],
        clientY: (centers as number[])[i * 2 + 1],
      });
    }
    await screen.findByTestId('captcha-ok');

    const user = userEvent.setup();
    await user.clear(screen.getByPlaceholderText('请输入密码'));
    await user.type(screen.getByPlaceholderText('请输入密码'), 'Admin@123456');
    await user.click(screen.getByRole('button', { name: '登录' }));

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/');
    });
    expect(getToken()).toBeNull();
  });

  it('redirects to force-change-password for a user who must change password', async () => {
    const router = renderLogin();
    await submitLogin('newbie', 'Admin@123456');

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/force-change-password');
    });
    expect(getToken()).toBeNull();
  });

  it('locks the account after ten failures and shows the wait hint', async () => {
    renderLogin();
    for (let i = 0; i < 10; i += 1) {
      // sequential on purpose — the mock counts attempts in order
      await submitLogin('locked-user', `bad-${i}`);
    }

    expect(await screen.findByText(/账号已锁定/)).toBeInTheDocument();
  }, 20000);
});

describe('LoginPage dev entry', () => {
  beforeEach(() => {
    clearToken();
    __authMock.reset();
  });

  it('keeps account-password login primary and shows dev login only as an auxiliary entry', async () => {
    renderLogin();

    expect(await screen.findByRole('button', { name: '登录' })).toBeInTheDocument();
    expect(screen.getByPlaceholderText('请输入用户名')).toHaveValue('');
    expect(screen.getByPlaceholderText('请输入密码')).toHaveValue('');
    expect(
      await screen.findByText('开发模式：仅本机可用，正式环境会自动关闭'),
    ).toBeInTheDocument();
    expect(await screen.findByRole('button', { name: '一键进入' })).toBeInTheDocument();
  });

  it('enters the workbench by clicking the dev entry', async () => {
    const router = renderLogin();
    const user = userEvent.setup();
    await user.click(await screen.findByRole('button', { name: '一键进入' }));

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/');
    });
    expect(getToken()).toBe('mock-admin-token');
  });

  it('auto-enters once when the URL carries ?dev=1', async () => {
    const router = renderLogin('/login?dev=1');

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/');
    });
    expect(getToken()).toBe('mock-admin-token');
  });

  it('keeps the standard form usable and shows the error when ?dev=1 auto entry fails', async () => {
    server.use(http.post('/api/auth/dev-login', () => fail(4002, '开发账号不可用')));
    renderLogin('/login?dev=1');

    expect(await screen.findByText('开发账号不可用')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '登录' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '一键进入' })).toBeInTheDocument();
    expect(getToken()).toBeNull();
  });

  it('shows only the standard form when the dev login endpoint is gone', async () => {
    server.use(
      http.post('/api/auth/dev-login', () => new Response(null, { status: 404 })),
    );
    renderLogin('/login?dev=1');

    expect(await screen.findByRole('button', { name: '登录' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '一键进入' })).not.toBeInTheDocument();
    expect(
      screen.queryByText('开发模式：仅本机可用，正式环境会自动关闭'),
    ).not.toBeInTheDocument();
  });
});
