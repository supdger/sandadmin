import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, getToken, setToken } from '@/lib/authToken';
import ForceChangePasswordPage from './ForceChangePasswordPage';
import { MOCK_PASSWORD } from '@/mocks/handlers/auth';

function renderPage() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  const router = createMemoryRouter(
    [
      { path: '/force-change-password', element: <ForceChangePasswordPage /> },
      { path: '/login', element: <div>登录页占位</div> },
      { path: '/', element: <div>首页占位</div> },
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

describe('ForceChangePasswordPage', () => {
  beforeEach(() => {
    clearToken();
  });

  it('按服务端策略展示规则，修改成功后使用新令牌进入系统', async () => {
    setToken('mock-admin-token');
    const router = renderPage();
    const user = userEvent.setup();

    expect(await screen.findByText('至少 10 个字符')).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('请输入当前密码'), MOCK_PASSWORD);
    await user.type(screen.getByPlaceholderText('请输入新密码'), 'Abcdef12345!');
    expect(await screen.findByText('密码强度很好')).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('请再输入一次新密码'), 'Abcdef12345!');
    await user.click(screen.getByRole('button', { name: '确认修改' }));

    await waitFor(() => expect(router.state.location.pathname).toBe('/'));
    expect(getToken()).not.toBeNull();
  });
});
