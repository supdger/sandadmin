import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter, Route, Routes } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { getAppearanceSettings } from '@/api/v1/systemSettings';
import { clearToken, setToken } from '@/lib/authToken';
import { resetV1Mock } from '@/mocks/handlers/_v1data';
import { server } from '@/mocks/server';
import { SettingsAppearancePage } from './SettingsAppearancePage';

const v1 = `${env.apiBaseUrl}/admin/v1`;
const STORAGE_KEY = 'sandadmin.mock.v1.settingsAppearance';

function renderPage(entry = '/system/settings') {
  setToken('mock-admin-token');
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <Routes>
          <Route path="/system/settings" element={<SettingsAppearancePage />} />
        </Routes>
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SettingsAppearancePage', () => {
  beforeEach(() => {
    resetV1Mock();
    window.localStorage.clear();
  });

  afterEach(() => {
    clearToken();
  });

  it('加载后展示四个标签和外观字段的已保存值', async () => {
    renderPage();

    expect(await screen.findByText('外观与基础信息')).toBeInTheDocument();
    expect(screen.getByText('登录与密码策略')).toBeInTheDocument();
    expect(screen.getByText('文件与通知服务')).toBeInTheDocument();
    expect(screen.getByText('开放接口与智能连接')).toBeInTheDocument();

    const nameInput = await screen.findByPlaceholderText('请输入系统名称');
    expect(nameInput).toHaveValue('SandAdmin 后台');
    expect(screen.getByPlaceholderText('请输入欢迎语')).toHaveValue('欢迎回来，先处理待办和安全提醒。');
    expect(screen.getByText('还没有设置标志')).toBeInTheDocument();
  });

  it('清空系统名称后给出校验提示且保存按钮不可用', async () => {
    renderPage();
    const nameInput = await screen.findByPlaceholderText('请输入系统名称');

    await userEvent.clear(nameInput);

    expect(await screen.findAllByText('这一项不能为空')).not.toHaveLength(0);
    expect(screen.getByRole('button', { name: '保存当前设置' })).toBeDisabled();
  });

  it('保存外观修改后写入浏览器持久化存储，重新读取仍是新值', async () => {
    renderPage();
    const nameInput = await screen.findByPlaceholderText('请输入系统名称');
    const welcomeInput = screen.getByPlaceholderText('请输入欢迎语');

    await userEvent.clear(nameInput);
    await userEvent.type(nameInput, '示例单位后台');
    await userEvent.clear(welcomeInput);
    await userEvent.type(welcomeInput, '早上好，先看今天的待办。');

    const saveButton = screen.getByRole('button', { name: '保存当前设置' });
    await waitFor(() => expect(saveButton).toBeEnabled());
    await userEvent.click(saveButton);

    await waitFor(() => {
      expect(window.localStorage.getItem(STORAGE_KEY) ?? '').toContain('示例单位后台');
    });
    const persisted = window.localStorage.getItem(STORAGE_KEY) ?? '';
    expect(persisted).toContain('早上好，先看今天的待办。');

    // 模拟刷新后重新拉取：mock 从持久化存储水合，仍是新值。
    const reloaded = await getAppearanceSettings();
    expect(reloaded.system_name).toBe('示例单位后台');
    expect(reloaded.welcome_message).toBe('早上好，先看今天的待办。');

    // 保存成功后表单回显服务端新值，保存按钮回到不可用（无待保存修改）。
    await waitFor(() => {
      expect(screen.getByPlaceholderText('请输入系统名称')).toHaveValue('示例单位后台');
    });
    expect(screen.getByRole('button', { name: '保存当前设置' })).toBeDisabled();
  });

  it('还原按钮把未保存的修改退回已保存值', async () => {
    renderPage();
    const nameInput = await screen.findByPlaceholderText('请输入系统名称');

    await userEvent.clear(nameInput);
    await userEvent.type(nameInput, '改了一半的名字');
    await userEvent.click(screen.getByRole('button', { name: '还原' }));

    expect(screen.getByPlaceholderText('请输入系统名称')).toHaveValue('SandAdmin 后台');
  });

  it('非外观标签只有说明文字，没有可填写控件，保存按钮禁用并写明原因', async () => {
    renderPage('/system/settings?tab=security');

    expect(await screen.findByText('登录与密码策略本批暂不提供')).toBeInTheDocument();
    expect(screen.getByText('这个标签页本批暂不提供设置，没有可保存的内容')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '保存当前设置' })).toBeDisabled();

    // 安全策略面板（当前激活的 tabpanel）里不允许出现任何输入控件。
    const panel = screen.getByRole('tabpanel');
    expect(panel.querySelector('input')).toBeNull();
    expect(panel.querySelector('button')).toBeNull();

    // 切到开放接口标签同样没有凭证表单。
    await userEvent.click(screen.getByText('开放接口与智能连接'));
    expect(await screen.findByText('开放接口与智能连接本批暂不提供')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '保存当前设置' })).toBeDisabled();
  });

  it('切换标签不卸载页面骨架，当前标签镜像进 ?tab=', async () => {
    renderPage();
    expect(await screen.findByPlaceholderText('请输入系统名称')).toBeInTheDocument();

    await userEvent.click(screen.getByText('文件与通知服务'));
    expect(await screen.findByText('文件与通知服务本批暂不提供')).toBeInTheDocument();
    // 页头标题、说明仍在原位，没有整页闪烁成空白或错误态。
    expect(screen.getByText('系统设置')).toBeInTheDocument();
  });

  it('加载失败时原位展示错误态和重试入口', async () => {
    server.use(
      http.get(`${v1}/settings/appearance`, () =>
        HttpResponse.json(
          { code: 'INTERNAL_ERROR', message: '系统出了点问题，请稍后再试。', request_id: 'test' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(await screen.findByText('系统出了点问题，请稍后再试。')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
    // 失败态下不出保存栏，避免给用户「还能保存」的错觉。
    expect(screen.queryByRole('button', { name: '保存当前设置' })).not.toBeInTheDocument();
  });
});
