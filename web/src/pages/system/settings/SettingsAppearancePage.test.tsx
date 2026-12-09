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
import { resetAppearanceMock } from '@/mocks/handlers/adminSystemSettings';
import { server } from '@/mocks/server';
import { SettingsAppearancePage } from './SettingsAppearancePage';

const base = `${env.apiBaseUrl}/admin/v1`;

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/system/settings']}>
        <SettingsAppearancePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}


function useInitialAppearance() {
  server.use(
    http.get(`${base}/settings/appearance`, () =>
      HttpResponse.json({
        code: 'OK',
        message: '操作成功',
        data: {
          logo_file_id: null,
          logo_url: null,
          system_name: 'SandAdmin',
          welcome_message: '欢迎使用 SandAdmin 管理后台',
          update_time: '2026-11-30T09:00:00',
        },
        request_id: 'settings-initial',
      }),
    ),
  );
}

describe('SettingsAppearancePage', () => {
  afterEach(() => {
    clearToken();
    server.resetHandlers();
    resetAppearanceMock();
  });

  it('正常展示外观设置，修改后能保存', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const nameInput = await screen.findByDisplayValue('SandAdmin');
    expect(screen.getByDisplayValue('欢迎使用 SandAdmin 管理后台')).toBeInTheDocument();
    expect(screen.getByText('系统图标')).toBeInTheDocument();

    await user.clear(nameInput);
    await user.type(nameInput, '沙盒后台');
    const save = screen.getByRole('button', { name: '保存' });
    expect(save).toBeEnabled();
    await user.click(save);

    expect(await screen.findByText('外观设置已保存')).toBeInTheDocument();
    expect(await screen.findByDisplayValue('沙盒后台')).toBeInTheDocument();
  });

  it('名称为空时不能保存并显示字段错误', async () => {
    setToken('mock-admin-token');
    useInitialAppearance();
    const user = userEvent.setup();
    renderPage();

    const nameInput = await screen.findByDisplayValue('SandAdmin');
    await user.clear(nameInput);

    expect(screen.getByText('不能为空')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled();
  });

  it('没有保存权限时控件只读', async () => {
    setToken('mock-viewer-token');
    useInitialAppearance();
    renderPage();

    const nameInput = await screen.findByDisplayValue('SandAdmin');
    expect(nameInput).toBeDisabled();
    expect(screen.getByRole('button', { name: '选择图片' })).toBeDisabled();
    expect(screen.getByRole('button', { name: '保存' })).toBeDisabled();
    expect(screen.getByText('当前账号只能查看，不能修改')).toBeInTheDocument();
  });

  it('接口失败时显示错误态和重试', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/settings/appearance`, () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '读取失败', request_id: 'settings-error' },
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
      http.get(`${base}/settings/appearance`, () =>
        HttpResponse.json(
          { code: 'PERMISSION_DENIED', message: '没有权限', request_id: 'settings-forbidden' },
          { status: 403 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('没有权限')).toBeInTheDocument();
  });
});
