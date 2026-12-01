import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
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
    expect(screen.getByText('演示服务汇总覆盖：数据库连接、缓存服务、后台队列、文件存储空间')).toBeInTheDocument();

    expect(screen.getByText('待办与安全提醒')).toBeInTheDocument();
    expect(screen.getByText('有账号还没有绑定双因素')).toBeInTheDocument();
    expect(screen.queryByText('普通参数已经很久没检查')).not.toBeInTheDocument();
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

    await userEvent.click((await screen.findAllByRole('button', { name: '去处理' }))[0]);
    await waitFor(() => expect(router.state.location.pathname).toBe('/system/user'));
  });

  it('账号汇总请求失败时卡片和提醒区在原位说明并可重试恢复', async () => {
    server.use(
      http.get('/api/admin/v1/users', () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '账号列表查询失败，请稍后再试', data: null, request_id: 'test' },
          { status: 500 },
        ),
      ),
    );
    setToken('mock-admin-token');
    renderPage();

    // 卡片原位失败说明 + 重试；不把在用账号数渲染成误导性的 0 人。
    expect((await screen.findAllByText('账号汇总没能加载出来')).length).toBeGreaterThan(0);
    expect(screen.getByText('在用账号数和双因素提醒暂时看不到')).toBeInTheDocument();
    expect(screen.queryByText(/^0 人$/)).not.toBeInTheDocument();
    expect(screen.getByText('在用账号数')).toBeInTheDocument();
    expect(screen.queryByText('普通参数已经很久没检查')).not.toBeInTheDocument();

    server.resetHandlers();
    await userEvent.click((await screen.findAllByRole('button', { name: '重试' }))[0]);
    await waitFor(() => expect(screen.queryByText('账号汇总没能加载出来')).not.toBeInTheDocument());
    expect((await screen.findAllByText(/^\d+ 人$/)).length).toBeGreaterThan(0);
  });

  it('服务汇总请求失败时只在服务卡片原位说明并可重试恢复', async () => {
    server.use(
      http.get('/api/admin/v1/dashboard/summary', () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '服务状态查询失败，请稍后再试', data: null, request_id: 'test' },
          { status: 500 },
        ),
      ),
    );
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('服务状态汇总没能加载出来')).toBeInTheDocument();
    expect((await screen.findAllByText(/^\d+ 人$/)).length).toBeGreaterThan(0);
    expect(screen.queryByText('数据库、缓存、队列和存储检查')).not.toBeInTheDocument();

    server.resetHandlers();
    await userEvent.click(screen.getByRole('button', { name: '重试' }));
    await waitFor(() => expect(screen.queryByText('服务状态汇总没能加载出来')).not.toBeInTheDocument());
    expect(await screen.findByText('运行正常')).toBeInTheDocument();
  });

  it('回收站请求失败时提醒区在原位说明并可重试恢复', async () => {
    server.use(
      http.get('/api/admin/v1/recycle-bin/items', () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '回收站查询失败，请稍后再试', data: null, request_id: 'test' },
          { status: 500 },
        ),
      ),
    );
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('回收站内容没能加载出来')).toBeInTheDocument();
    // 账号汇总不受影响，仍正常出数字。
    expect((await screen.findAllByText(/^\d+ 人$/)).length).toBeGreaterThan(0);

    server.resetHandlers();
    await userEvent.click(await screen.findByRole('button', { name: '重试' }));
    await waitFor(() => expect(screen.queryByText('回收站内容没能加载出来')).not.toBeInTheDocument());
  });
});
