import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { WorkbenchPage } from './WorkbenchPage';

function renderPage(entry = '/') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  const router = createMemoryRouter(
    [
      { path: '/', element: <WorkbenchPage /> },
      { path: '/system/user', element: <div>账号页</div> },
      { path: '/system/recycle', element: <div>回收站页</div> },
      { path: '/system/params', element: <div>参数页</div> },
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

describe('WorkbenchPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('renders the enterprise IT workbench header, summary cards and reminders', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('系统工作台')).toBeInTheDocument();
    expect(screen.getByText('管理本单位账号、插件与系统运行状态')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '新建后台账号' })).toBeInTheDocument();

    expect(await screen.findByText('在用账号数')).toBeInTheDocument();
    expect(screen.getByText('当前在线人数')).toBeInTheDocument();
    expect(screen.getByText('已启用插件数')).toBeInTheDocument();
    expect(screen.getByText('系统服务状态')).toBeInTheDocument();
    expect(screen.getByText('运行正常')).toBeInTheDocument();

    expect(screen.getByText('待办与安全提醒')).toBeInTheDocument();
    expect(screen.getByText('普通参数已经很久没检查')).toBeInTheDocument();
    expect(screen.queryByText(/律所/)).not.toBeInTheDocument();
  });

  it('新建后台账号 jumps to the ordinary account creation path', async () => {
    setToken('mock-admin-token');
    const router = renderPage();

    await userEvent.click(await screen.findByRole('button', { name: '新建后台账号' }));

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/system/user');
      expect(router.state.location.search).toBe('?create=1');
    });
  });

  it('reminder actions only navigate to pages available in this batch', async () => {
    setToken('mock-admin-token');
    const router = renderPage();

    await userEvent.click((await screen.findAllByRole('button', { name: '去处理' })).at(-1)!);
    await waitFor(() => expect(router.state.location.pathname).toBe('/system/params'));
  });
});
