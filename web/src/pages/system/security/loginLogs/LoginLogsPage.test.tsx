import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { LoginLogsPage } from './LoginLogsPage';

const base = `${env.apiBaseUrl}/admin/v1`;

function renderPage(entry = '/system/login-log') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <LoginLogsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('LoginLogsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('有权限的模拟身份能看全部登录记录且没有新建或删除入口', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('登录日志')).toBeInTheDocument();
    expect(await screen.findByText('当前可以查看全部账号的登录记录')).toBeInTheDocument();
    expect(await screen.findByText('张三')).toBeInTheDocument();
    expect(screen.getByText('只读用户')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '新建' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '删除' })).not.toBeInTheDocument();
  });

  it('普通模拟身份只看本人登录记录', async () => {
    setToken('mock-viewer-token');
    renderPage();

    expect(await screen.findByText('当前只显示你本人的登录记录')).toBeInTheDocument();
    expect(await screen.findByText('只读用户')).toBeInTheDocument();
    expect(screen.queryByText('张三')).not.toBeInTheDocument();
  });

  it('按结果和时间筛得出记录，远过去时间显示空态', async () => {
    setToken('mock-admin-token');
    const today = new Date();
    const pad = (num: number) => String(num).padStart(2, '0');
    const day = `${today.getFullYear()}-${pad(today.getMonth() + 1)}-${pad(today.getDate())}`;
    renderPage(`/system/login-log?result=failed&login_time_from=${day}&login_time_to=${day}`);

    expect(await screen.findAllByText('登录失败')).not.toHaveLength(0);
    expect(screen.queryByText('登录成功')).not.toBeInTheDocument();

    renderPage('/system/login-log?login_time_from=2000-01-01&login_time_to=2000-01-02');
    expect(await screen.findByText('这个时间范围没有登录记录')).toBeInTheDocument();
  });

  it('详情用中文标签展示且敏感信息保持打码', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const buttons = await screen.findAllByRole('button', { name: /查看详情/ });
    await user.click(buttons[0]);

    expect(await screen.findByText('登录详情')).toBeInTheDocument();
    expect(screen.getByText('网络地址')).toBeInTheDocument();
    expect(screen.getByText('121.32.*.*')).toBeInTheDocument();
    expect(screen.getAllByText('ad***n').length).toBeGreaterThan(0);
    expect(screen.queryByText('username_input')).not.toBeInTheDocument();
    expect(screen.queryByText('user_agent')).not.toBeInTheDocument();
    expect(screen.queryByText('admin')).not.toBeInTheDocument();
  });

  it('分页到第二页并显示对应登录记录', async () => {
    setToken('mock-admin-token');
    const logOf = (index: number) => ({
      id: `login-page-${index}`,
      username_input: `pa***${index}`,
      nickname: `分页登录${index}`,
      succeeded: true,
      reason: null,
      ip: '10.*.*.*',
      location: '内网地址',
      device_label: '测试设备',
      login_time: '2026-12-01T10:00:00',
    });
    server.use(
      http.get(`${base}/login-logs`, ({ request }) => {
        const url = new URL(request.url);
        const page = Number(url.searchParams.get('page') ?? '1');
        const all = Array.from({ length: 11 }, (_, index) => logOf(index + 1));
        return HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: {
            items: all.slice((page - 1) * 10, page * 10),
            total: all.length,
            page,
            page_size: 10,
            scope: 'all',
          },
          request_id: 'login-page-test',
        });
      }),
    );
    const user = userEvent.setup();
    renderPage();

    expect(await screen.findByText('分页登录1')).toBeInTheDocument();
    await user.click(screen.getByLabelText('Page 2'));
    expect(await screen.findByText('分页登录11')).toBeInTheDocument();
  });

  it('接口失败时显示错误态和重试', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/login-logs`, () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '查询失败', request_id: 'login-error' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });

  it('接口返回 403 时显示无权限态', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/login-logs`, () =>
        HttpResponse.json(
          { code: 'PERMISSION_DENIED', message: '没有权限', request_id: 'login-forbidden' },
          { status: 403 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
  });
});
