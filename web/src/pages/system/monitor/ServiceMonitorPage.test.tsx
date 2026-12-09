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
import { ServiceMonitorPage } from './ServiceMonitorPage';

if (typeof globalThis.ResizeObserver === 'undefined') {
  globalThis.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
}

const base = `${env.apiBaseUrl}/admin/v1`;

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/system/monitor']}>
        <ServiceMonitorPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('ServiceMonitorPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('渲染四张服务状态卡并显示白话名称', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('数据库连接')).toBeInTheDocument();
    expect(screen.getByText('缓存服务')).toBeInTheDocument();
    expect(screen.getByText('后台队列')).toBeInTheDocument();
    expect(screen.getByText('文件存储空间')).toBeInTheDocument();
  });

  it('正常与异常状态同时可见且带状态色标签', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('数据库连接');
    expect(screen.getAllByText('正常').length).toBe(2);
    expect(screen.getByText('需要注意')).toBeInTheDocument();
    expect(screen.getByText('异常')).toBeInTheDocument();
    expect(screen.getByText('异常').closest('.semi-tag')).toHaveClass('semi-tag-red-light');
    expect(screen.getByText('需要注意').closest('.semi-tag')).toHaveClass('semi-tag-yellow-light');
  });

  it('每张卡都有白话处理建议', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('数据库连接');
    expect(screen.getAllByText('处理建议').length).toBe(4);
    expect(screen.getByText(/尽快清理不再需要的旧文件/)).toBeInTheDocument();
    expect(screen.getByText(/先观察排队数量是否继续增加/)).toBeInTheDocument();
  });

  it('页面没有图表和启停类操作按钮', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('数据库连接');
    expect(document.querySelector('canvas')).toBeNull();
    expect(screen.queryByRole('switch')).not.toBeInTheDocument();
  });

  it('请求失败时在原位显示错误态', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/service-monitor`, () =>
        HttpResponse.json({ code: 'INTERNAL', message: 'x', request_id: 'r' }, { status: 500 }),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
  });


  it('接口返回 403 时显示无权限态', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/service-monitor`, () =>
        HttpResponse.json(
          { code: 'PERMISSION_DENIED', message: '没有权限', request_id: 'monitor-forbidden' },
          { status: 403 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
    expect(screen.getByText(/联系管理员开通/)).toBeInTheDocument();
  });
});
