import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { resetV1Mock } from '@/mocks/handlers/_v1data';
import { SystemParamsPage } from './SystemParamsPage';

function renderPage() {
  // 贴近真实应用的全局 QueryClient（retry: 1）；retryDelay 只缩短等待，
  // 不改变重试次数语义，避免用例依赖真实的一秒退避。
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: 1, retryDelay: 10 } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/system/params']}>
        <SystemParamsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SystemParamsPage', () => {
  beforeEach(() => {
    resetV1Mock();
    window.history.pushState({}, '', '/system/params');
    setToken('mock-admin-token');
  });

  afterEach(() => {
    clearToken();
    window.history.pushState({}, '', '/');
  });

  it('空状态有下一步出口，重新加载后能拿回参数', async () => {
    server.use(
      http.get('/api/admin/v1/params', () =>
        HttpResponse.json({
          code: 'OK',
          message: '操作成功',
          data: { items: [] },
          request_id: 'test',
        }),
      ),
    );
    renderPage();

    expect(await screen.findByText('还没有可配置的普通参数')).toBeInTheDocument();
    const reload = await screen.findByRole('button', { name: '重新加载' });

    server.resetHandlers();
    await userEvent.click(reload);
    expect(await screen.findByDisplayValue('SandAdmin 后台')).toBeInTheDocument();
  });

  it('清空一个文本项时只有这一项提示需要填写', async () => {
    renderPage();

    const displayName = await screen.findByDisplayValue('SandAdmin 后台');
    expect(screen.queryByText('这一项需要填写')).not.toBeInTheDocument();

    await userEvent.clear(displayName);
    // 只有被清空的这一项出现提示，另一文本项不串行。
    expect((await screen.findAllByText('这一项需要填写')).length).toBe(1);

    const notice = screen.getByDisplayValue('先处理账号和安全提醒，再查看系统运行状态。');
    await userEvent.clear(notice);
    expect((await screen.findAllByText('这一项需要填写')).length).toBe(2);
  });

  it('清空必填项后保存按钮禁用，填回后恢复可保存', async () => {
    renderPage();

    const displayName = await screen.findByDisplayValue('SandAdmin 后台');
    const saveButton = screen.getByRole('button', { name: '保存当前参数' });
    // 没有改动时不需要保存；一旦改动或校验状态变化，按钮再按可保存性切换。
    expect(saveButton).toBeDisabled();

    await userEvent.clear(displayName);
    expect(screen.getByRole('button', { name: '保存当前参数' })).toBeDisabled();

    await userEvent.type(displayName, '恢复名称');
    expect(screen.getByRole('button', { name: '保存当前参数' })).not.toBeDisabled();
  });

  it('数字项越界只提示这一项，文本项不串行', async () => {
    renderPage();

    const pageSize = await screen.findByDisplayValue('20');
    expect(screen.queryByText(/之间的数字/)).not.toBeInTheDocument();

    await userEvent.clear(pageSize);
    // 清空后越界提示只出现在这个数字项下，且只有一条。
    expect((await screen.findAllByText(/之间的数字/)).length).toBe(1);
    expect(screen.queryByText('这一项需要填写')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: '保存当前参数' })).toBeDisabled();
  });

  it('mock_fault=1 时首载耗尽自动重试后原位展示失败说明和重试，不改 URL 重试后恢复', async () => {
    window.history.pushState({}, '', '/system/params?mock_fault=1');
    renderPage();

    // 首载首次请求和自动重试（retry: 1）都被注入故障，两次失败耗尽后
    // 才进入原位失败态——不是第一次 500 就立刻亮出。
    expect(await screen.findByText('系统出了点问题，请稍后再试。')).toBeInTheDocument();
    expect(screen.queryByText('SandAdmin 后台')).not.toBeInTheDocument();

    // 故障此时已自愈：URL 仍带 mock_fault=1 时点重试，第三次请求放行，原位恢复。
    await userEvent.click(await screen.findByRole('button', { name: '重试' }));
    expect(window.location.search).toContain('mock_fault=1');
    expect(await screen.findByDisplayValue('SandAdmin 后台')).toBeInTheDocument();
  });

  it('普通参数保存后仍是新值，安全策略键不在页面里', async () => {
    renderPage();

    const displayName = await screen.findByDisplayValue('SandAdmin 后台');
    await userEvent.clear(displayName);
    await userEvent.type(displayName, '点测系统名称');
    await userEvent.click(screen.getByRole('button', { name: '保存当前参数' }));

    await waitFor(() => expect(screen.getByDisplayValue('点测系统名称')).toBeInTheDocument());
    // 持久化生效：重新请求拿到的还是新值。
    expect(window.localStorage.getItem('sandadmin.mock.v1.params') ?? '').toContain('点测系统名称');
    // 页面只有 3 个普通参数输入行，安全策略项不在其中。
    expect(screen.queryByDisplayValue(/密码/)).not.toBeInTheDocument();
  });
});
