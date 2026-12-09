import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { AppLogo } from './AppLogo';

function renderLogo(collapsed = false) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <AppLogo collapsed={collapsed} />
    </QueryClientProvider>,
  );
}

describe('AppLogo', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
  });

  it('展开态渲染图标与系统名', () => {
    renderLogo();
    expect(screen.getByText(env.appName)).toBeInTheDocument();
  });

  it('折叠态只渲染图标不渲染系统名', () => {
    renderLogo(true);
    expect(screen.queryByText(env.appName)).not.toBeInTheDocument();
  });


  it('读取外观设置后显示服务端系统名称', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${env.apiBaseUrl}/admin/v1/settings/appearance`, () =>
        HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: {
            logo_file_id: null,
            logo_url: null,
            system_name: '沙盒运营后台',
            welcome_message: '欢迎回来',
            update_time: '2026-12-01T10:00:00',
          },
          request_id: 'appearance-test',
        }),
      ),
    );
    renderLogo();

    expect(await screen.findByText('沙盒运营后台')).toBeInTheDocument();
  });
});
