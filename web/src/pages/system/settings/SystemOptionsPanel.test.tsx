import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { getMe } from '@/api/v1/me';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { clearToken, setToken } from '@/lib/authToken';
import { resetSystemOptionsMock } from '@/mocks/handlers/adminSystemOptions';
import { server } from '@/mocks/server';
import { SystemOptionsPanel } from './SystemOptionsPanel';

async function renderPanel() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  await queryClient.prefetchQuery({ queryKey: ME_QUERY_KEY, queryFn: getMe });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <SystemOptionsPanel />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SystemOptionsPanel', () => {
  afterEach(() => {
    cleanup();
    // Semi 的弹窗和提示渲染在 root 外的 portal，RTL 卸载组件不会顺手清掉。
    document.querySelectorAll('.semi-portal,.semi-toast-wrapper').forEach((node) => node.remove());
    document.body.style.cssText = '';
    clearToken();
    server.resetHandlers();
    resetSystemOptionsMock();
  });

  it('展示配置项并能编辑保存，提示立即生效', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    await renderPanel();

    const row = await screen.findByRole('row', { name: /登录保持时间/ });
    await user.click(within(row).getByRole('button', { name: '编辑' }));
    const value = await screen.findByDisplayValue('120');
    await user.clear(value);
    await user.type(value, '180');
    await user.click(screen.getByRole('button', { name: '保存配置' }));

    expect(await screen.findByText('配置已保存，马上生效')).toBeInTheDocument();
    expect(await screen.findByText('180')).toBeInTheDocument();
  });

  it('新增配置先做必填校验', { timeout: 15000 }, async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    await renderPanel();

    await user.click(await screen.findByText('新增配置', undefined, { timeout: 10000 }));
    await user.click(screen.getByRole('button', { name: '保存配置' }));
    expect(await screen.findByText('配置键要用小写英文、数字、下划线和点')).toBeInTheDocument();
    expect(screen.getByText('配置名称不能为空')).toBeInTheDocument();

    await user.type(screen.getByPlaceholderText('例如 file.upload_max_mb'), 'task.custom_notice');
    await user.click(screen.getByRole('button', { name: '保存配置' }));
    expect(screen.queryByText('配置键要用小写英文、数字、下划线和点')).not.toBeInTheDocument();
    expect(screen.getByText('配置名称不能为空')).toBeInTheDocument();
  });

  it('可以停用和重新启用配置项', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    await renderPanel();

    const row = await screen.findByRole('row', { name: /登录保持时间/ });
    await user.click(within(row).getByRole('button', { name: '停用' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByText('停用'));

    expect(await screen.findByText('配置已停用，马上生效')).toBeInTheDocument();
    expect(await within(await screen.findByRole('row', { name: /登录保持时间/ })).findByText('停用')).toBeInTheDocument();
  });

  it('自定义配置可以删除，内置配置没有删除按钮', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    await renderPanel();

    const customRow = await screen.findByRole('row', { name: /任务失败重试次数/ });
    expect(within(customRow).queryByRole('button', { name: '删除' })).toBeInTheDocument();
    const builtinRow = await screen.findByRole('row', { name: /登录保持时间/ });
    expect(within(builtinRow).queryByRole('button', { name: '删除' })).not.toBeInTheDocument();

    await user.click(within(customRow).getByRole('button', { name: '删除' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(within(dialog).getByText('删除'));

    expect(await screen.findByText('配置已删除')).toBeInTheDocument();
  });
});
