import type { ReactNode } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { describe, expect, it } from 'vitest';

import RecoveryRequestPage from './RecoveryRequestPage';

function wrap({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return (
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/security/recovery']}>{children}</MemoryRouter>
    </QueryClientProvider>
  );
}

describe('RecoveryRequestPage', () => {
  it('短信找回全流程：发送、验码、强度反馈并重置成功', async () => {
    const user = userEvent.setup();
    render(<RecoveryRequestPage />, { wrapper: wrap });

    await user.type(await screen.findByPlaceholderText('请输入用户名、手机号或邮箱'), 'admin');
    await user.click(screen.getByRole('button', { name: '发送短信验证码' }));
    expect(await screen.findByText('如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。')).toBeInTheDocument();

    await user.type(screen.getByPlaceholderText('请输入 6 位验证码'), '123456');
    await user.click(screen.getByRole('button', { name: '下一步' }));

    const newPassword = await screen.findByPlaceholderText('请输入新密码');
    await user.type(newPassword, 'Abcdef12345!');
    expect(await screen.findByText('密码强度很好')).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'Abcdef12345!');
    await user.click(screen.getByRole('button', { name: '确认重置' }));

    expect(await screen.findByText('密码已重置')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '去登录' })).toBeInTheDocument();
  });
});
