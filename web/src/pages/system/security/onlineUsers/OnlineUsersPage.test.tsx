import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { OnlineUsersPage } from './OnlineUsersPage';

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

describe('OnlineUsersPage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('按姓名、进入时间、地区和设备类型展示在线人员', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('在线用户')).toBeInTheDocument();
    expect(await screen.findByText('张三')).toBeInTheDocument();
    expect(screen.getByText('山东济南')).toBeInTheDocument();
    expect(screen.getByText('内网地址')).toBeInTheDocument();
    expect(screen.getByText('未知地区')).toBeInTheDocument();
    expect(screen.getByText('电脑')).toBeInTheDocument();
    expect(screen.getByText('手机')).toBeInTheDocument();
  });

  it('强制下线先出确认，确认后该行按模拟数据变成已下线', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const buttons = await screen.findAllByRole('button', { name: /强制下线/ });
    await user.click(buttons[0]);

    expect(await screen.findByText(/强制下线张三？/)).toBeInTheDocument();
    expect(screen.getByText(/不会真的断开对方设备/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '再想想' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'close' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: '确认强制下线' }));

    expect(await screen.findByText('已下线')).toBeInTheDocument();
    expect(await screen.findByText('已按模拟数据把张三标记为已下线')).toBeInTheDocument();
  });

  it('没有其他在线人员时使用指定空态文案', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get('/api/admin/v1/online-users', () =>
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
});
