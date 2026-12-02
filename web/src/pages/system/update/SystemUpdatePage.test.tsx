import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { SystemUpdatePage } from './SystemUpdatePage';

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <SystemUpdatePage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SystemUpdatePage（/system/update 同为生产查看页）', () => {
  beforeEach(() => {
    setToken('mock-admin-token');
  });
  afterEach(() => {
    clearToken();
  });

  it('与 /system/plugins 是同一个只读查看页', async () => {
    renderPage();
    expect(await screen.findByText('流程审批')).toBeInTheDocument();
    expect(screen.getByText('插件与系统版本')).toBeInTheDocument();
    expect(screen.getByText('查看当前系统版本与已安装插件运行状态')).toBeInTheDocument();
    expect(screen.getByText(/网页上不能安装、升级或停用插件/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '查看升级与新装插件说明' })).toBeInTheDocument();
  });

  it('没有在线升级、上传升级包、再检查一次等旧入口', async () => {
    renderPage();
    await screen.findByText('流程审批');

    expect(screen.queryByText(/升级到/)).not.toBeInTheDocument();
    expect(screen.queryByText('上传升级包')).not.toBeInTheDocument();
    expect(screen.queryByText('再检查一次')).not.toBeInTheDocument();
    expect(screen.queryByText(/再试一次/)).not.toBeInTheDocument();
    const names = screen.getAllByRole('button').map((b) => b.textContent ?? '');
    for (const name of names) {
      expect(name).not.toMatch(/上传/);
      expect(name).not.toMatch(/^升级/);
    }
  });

  it('使用说明抽屉同样可用', async () => {
    renderPage();
    await screen.findByText('流程审批');
    await userEvent.click(screen.getAllByRole('button', { name: '使用说明' })[0]);
    const content = await screen.findByTestId('plugin-guide-content');
    expect(content.querySelector('h1')?.textContent).toBe('流程审批使用说明');
    expect(content.querySelector('table')).not.toBeNull();
  });
});
