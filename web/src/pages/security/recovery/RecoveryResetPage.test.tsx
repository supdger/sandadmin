import type { ReactNode } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import { __securityMock } from '@/mocks/handlers/adminSecurity';
import RecoveryResetPage from './RecoveryResetPage';

function wrap({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return (
    <QueryClientProvider client={client}>
      <MemoryRouter initialEntries={['/recovery/reset']}>{children}</MemoryRouter>
    </QueryClientProvider>
  );
}

describe('RecoveryResetPage', () => {
  afterEach(() => {
    __securityMock.reset();
    window.history.replaceState(null, '', '/');
  });

  it('读取邮件 fragment 令牌后立即清地址栏，并完成重置', async () => {
    const token = __securityMock.issueEmailToken();
    window.history.replaceState(null, '', `/recovery/reset#token=${token}`);
    const user = userEvent.setup();
    render(<RecoveryResetPage />, { wrapper: wrap });

    await user.type(await screen.findByPlaceholderText('请输入新密码'), 'Abcdef12345!');
    expect(window.location.hash).toBe('');
    expect(await screen.findByText('密码强度很好')).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'Abcdef12345!');
    await user.click(screen.getByRole('button', { name: '确认重置' }));

    expect(await screen.findByText('密码已重置')).toBeInTheDocument();
  });
});
