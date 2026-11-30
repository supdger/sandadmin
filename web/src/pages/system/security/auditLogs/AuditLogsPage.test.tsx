import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { AuditLogsPage } from './AuditLogsPage';

function renderPage(entry = '/system/audit-log') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <AuditLogsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('AuditLogsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('默认能看到一条模拟改动且没有删除或查看明文入口', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('操作审计')).toBeInTheDocument();
    expect(await screen.findByText('停用了账号「张三」')).toBeInTheDocument();
    expect(screen.getAllByText('账号管理').length).toBeGreaterThan(0);
    expect(screen.queryByRole('button', { name: '删除' })).not.toBeInTheDocument();
    expect(screen.queryByText('查看明文')).not.toBeInTheDocument();
  });

  it('按操作人和操作类型筛得出对应记录', async () => {
    setToken('mock-admin-token');
    renderPage('/system/audit-log?actor=%E7%AE%A1%E7%90%86%E5%91%98&module=dict');

    expect(await screen.findByText('修改了选项组「客户来源」')).toBeInTheDocument();
    expect(screen.queryByText('停用了账号「张三」')).not.toBeInTheDocument();
  });

  it('改动详情用白话展示修改前和修改后', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const buttons = await screen.findAllByRole('button', { name: /查看改动详情/ });
    await user.click(buttons[0]);

    expect(await screen.findByText('改动详情')).toBeInTheDocument();
    expect(screen.getByText('修改项名称')).toBeInTheDocument();
    expect(screen.getByText('修改前内容')).toBeInTheDocument();
    expect(screen.getByText('修改后内容')).toBeInTheDocument();
    expect(screen.getByText('使用状态')).toBeInTheDocument();
    expect(screen.getByText('启用')).toBeInTheDocument();
    expect(screen.getByText('停用')).toBeInTheDocument();
    expect(screen.queryByText('status')).not.toBeInTheDocument();
  });

  it('手机号、邮箱和凭证在详情里保持打码', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage('/system/audit-log?actor=%E6%9D%8E%E5%9B%9B');

    const button = await screen.findByRole('button', { name: /查看改动详情/ });
    await user.click(button);

    expect(await screen.findByText('138****0002')).toBeInTheDocument();
    expect(screen.getByText('li***@example.com')).toBeInTheDocument();
    expect(screen.queryByText('13800000002')).not.toBeInTheDocument();
    expect(screen.queryByText('li@example.com')).not.toBeInTheDocument();
  });

  it('远过去时间筛不到记录时空态给出下一步', async () => {
    setToken('mock-admin-token');
    renderPage('/system/audit-log?create_time_from=2000-01-01&create_time_to=2000-01-02');

    expect(await screen.findByText('没有查到改动记录')).toBeInTheDocument();
    expect(screen.getByText('换一个时间、操作人或类型再查')).toBeInTheDocument();
  });
});
