import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { AuditLogsPage } from './AuditLogsPage';

if (typeof globalThis.ResizeObserver === 'undefined') {
  globalThis.ResizeObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
  } as unknown as typeof ResizeObserver;
}

function renderPage(initialEntry = '/system/logs/audit') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <AuditLogsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('AuditLogsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('展示操作日志列表与只读提示', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('操作日志')).toBeInTheDocument();
    expect(await screen.findByText('保存了角色运营专员的权限')).toBeInTheDocument();
    expect(screen.getByText('编辑了用户张三')).toBeInTheDocument();
    expect(screen.getByText('日志只能查看，不能修改、删除或导出')).toBeInTheDocument();
  });

  it('按模块筛选后只展示对应日志', async () => {
    setToken('mock-admin-token');
    renderPage('/system/logs/audit?module=user');

    expect(await screen.findByText('编辑了用户张三')).toBeInTheDocument();
    expect(screen.queryByText('保存了角色运营专员的权限')).not.toBeInTheDocument();
  });

  it('打开详情时展示脱敏后的变更内容', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage('/system/logs/audit?module=user');

    const detailButton = await screen.findByRole('button', { name: '详情' });
    await user.click(detailButton);

    expect(await screen.findByText('日志详情')).toBeInTheDocument();
    expect(screen.getByText(/\[已脱敏\]/)).toBeInTheDocument();
    expect(screen.queryByText(/13800000003/)).not.toBeInTheDocument();
    expect(screen.getByText('req-audit-8001')).toBeInTheDocument();
  });

  it('筛选无结果时展示空态和清空入口', async () => {
    setToken('mock-admin-token');
    renderPage('/system/logs/audit?keyword=%E4%B8%8D%E5%AD%98%E5%9C%A8');

    expect(await screen.findByText('没有找到符合条件的日志')).toBeInTheDocument();
    expect(screen.getAllByRole('button', { name: /清空筛选条件/ }).length).toBeGreaterThan(0);
  });
});
