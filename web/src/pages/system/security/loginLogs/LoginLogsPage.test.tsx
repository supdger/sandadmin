import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { LoginLogsPage } from './LoginLogsPage';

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
});
