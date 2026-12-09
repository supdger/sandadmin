import '@douyinfe/semi-ui/react19-adapter';
import '@/i18n/i18n';

import type { ReactElement } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { http } from 'msw';
import { describe, expect, it } from 'vitest';

import { server } from '@/mocks/server';
import { okV1, v1Base } from '@/mocks/handlers/_v1';
import RecoveryRequestPage from './RecoveryRequestPage';
import RecoveryResetPage from './RecoveryResetPage';

function renderWithRouter(element: ReactElement, path: string) {
  const router = createMemoryRouter(
    [
      { path: '/recovery', element },
      { path: '/recovery/reset', element },
      { path: '/login', element: <div>登录页占位</div> },
    ],
    { initialEntries: [path] },
  );
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return router;
}

describe('RecoveryRequestPage', () => {
  it('shows the fixed server message after applying', async () => {
    renderWithRouter(<RecoveryRequestPage />, '/recovery');
    const user = userEvent.setup();
    await user.type(await screen.findByPlaceholderText('请输入账号、手机号或邮箱'), 'missing-user');
    await user.click(screen.getByRole('button', { name: '发送重置邮件' }));

    expect(
      await screen.findByText('如果该账号可以使用邮箱找回密码，重置邮件已经发出。请按邮件提示继续。'),
    ).toBeInTheDocument();
  });
  it('completes the sms code, password and success flow without putting the ticket in the URL', async () => {
    server.use(
      http.get(`${v1Base}/auth/recovery/capability`, () =>
        okV1({ available: true, channels: ['sms', 'email'] }),
      ),
    );
    renderWithRouter(<RecoveryRequestPage />, '/recovery');
    const user = userEvent.setup();
    await user.type(await screen.findByPlaceholderText('请输入账号、手机号或邮箱'), '13800000000');
    await user.click(screen.getByRole('button', { name: '发送短信验证码' }));

    expect(
      await screen.findByText('如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。'),
    ).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('请输入 6 位验证码'), '123456');
    await user.click(screen.getByRole('button', { name: '验证验证码' }));

    await user.type(await screen.findByPlaceholderText('请输入新密码'), 'Newpass123');
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'Newpass123');
    await user.click(screen.getByRole('button', { name: '确认重置' }));

    expect(await screen.findByText('密码已重置')).toBeInTheDocument();
    expect(window.location.hash).toBe('');
  });
});

describe('RecoveryResetPage', () => {
  it('verifies a fragment token, clears the address bar and resets the password', async () => {
    const token = 'a'.repeat(64);
    window.history.replaceState(null, '', `/recovery/reset#token=${token}`);
    renderWithRouter(<RecoveryResetPage />, '/recovery/reset');

    expect(await screen.findByText('设置新密码')).toBeInTheDocument();
    expect(window.location.hash).toBe('');

    const user = userEvent.setup();
    await user.type(screen.getByPlaceholderText('请输入新密码'), 'Newpass123');
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'Newpass123');
    await user.click(screen.getByRole('button', { name: '确认重置' }));

    expect(await screen.findByText('密码已重置')).toBeInTheDocument();
  });

  it('rejects a malformed token without showing a reset form', async () => {
    window.history.replaceState(null, '', '/recovery/reset#token=bad');
    renderWithRouter(<RecoveryResetPage />, '/recovery/reset');

    expect(await screen.findByText('链接已失效，请重新申请')).toBeInTheDocument();
    expect(screen.queryByPlaceholderText('请输入新密码')).not.toBeInTheDocument();
  });
});
