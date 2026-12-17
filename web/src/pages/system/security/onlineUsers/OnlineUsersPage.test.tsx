import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { OnlineUsersPage } from './OnlineUsersPage';

const base = `${env.apiBaseUrl}/admin/v1`;

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/system/online-users']}>
        <OnlineUsersPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function forbidden() {
  return HttpResponse.json(
    { code: 'PERMISSION_DENIED', message: '没有执行该操作的权限', request_id: 'test-forbidden' },
    { status: 403 },
  );
}

describe('OnlineUsersPage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('按姓名、进入时间、地区和设备类型只读展示在线人员', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('在线用户')).toBeInTheDocument();
    expect(await screen.findByText('张三')).toBeInTheDocument();
    expect(screen.getByText('山东济南')).toBeInTheDocument();
    expect(screen.getByText('内网地址')).toBeInTheDocument();
    expect(screen.getByText('未知地区')).toBeInTheDocument();
    expect(screen.getByText('电脑')).toBeInTheDocument();
    expect(screen.getByText('手机')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /强制下线/ })).not.toBeInTheDocument();
  });

  it('没有其他在线人员时使用指定空态文案', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/online-users`, () =>
        HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: { items: [] },
          request_id: 'test-online-empty',
        }),
      ),
    );
    renderPage();

    expect(await screen.findByText('当前没有其他在线人员')).toBeInTheDocument();
  });

  it('接口失败时显示错误态并能重试', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/online-users`, () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '在线人员查询失败', request_id: 'test-error' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });

  it('没有权限时显示 403 而不是普通加载失败', async () => {
    setToken('mock-viewer-token');
    server.use(http.get(`${base}/online-users`, forbidden));
    renderPage();

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
    expect(screen.getByText(/联系管理员开通/)).toBeInTheDocument();
  });
});
