import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { DeptsPage } from './DeptsPage';

function renderPage(initialEntry = '/system/dept') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <DeptsPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('DeptsPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('renders the dept tree with leaders and user counts', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('沙盒网络')).toBeInTheDocument();
    expect(screen.getByText('技术部')).toBeInTheDocument();
    // 默认展开前两层：后端组/前端组（第三层）也在树里。
    expect(screen.getByText('后端组')).toBeInTheDocument();
    expect(screen.getByText('运营部')).toBeInTheDocument();
    // 无负责人显示「未设置」。
    expect(screen.getAllByText('未设置').length).toBeGreaterThan(0);
  });

  it('opens the create drawer from the header button', async () => {
    setToken('mock-admin-token');
    renderPage();

    await screen.findByText('沙盒网络');
    await userEvent.click(screen.getByRole('button', { name: /新建部门/ }));

    // 抽屉表单字段（「部门名称」同时是表格列名，用只在表单出现的标签断言）。
    expect(await screen.findByText('上级部门')).toBeInTheDocument();
    expect(screen.getByText('联系电话')).toBeInTheDocument();
  });

  it('删除同时有人和下级部门的部门时，阻断提示给出去看成员和下级部门两条路', async () => {
    setToken('mock-admin-token');
    renderPage();

    const cell = await screen.findByText('技术部');
    const row = cell.closest('tr');
    expect(row).not.toBeNull();
    await userEvent.click(within(row as HTMLElement).getByRole('button', { name: '更多' }));
    const remove = await screen.findByText('删除');
    expect(remove.closest('[aria-disabled="true"]')).toBeNull();
    await userEvent.click(remove);

    expect(await screen.findByText('技术部现在还不能删除')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '去看这 5 个人' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '去看这 2 个下级部门' })).toBeInTheDocument();
    expect(screen.queryByText('已删除「技术部」')).not.toBeInTheDocument();
  });

  it('hides write controls for view-only accounts', async () => {
    setToken('mock-viewer-token');
    renderPage();

    await screen.findByText('沙盒网络');
    expect(screen.queryByRole('button', { name: /新建部门/ })).not.toBeInTheDocument();
    expect(screen.queryByText('⋮⋮')).not.toBeInTheDocument();
  });

  it('状态筛选只保留符合条件的部门和必要祖先', async () => {
    setToken('mock-admin-token');
    renderPage('/system/dept?status=disabled');

    expect(await screen.findByText('运营部')).toBeInTheDocument();
    expect(screen.queryByText('技术部')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: '刷新' })).toBeInTheDocument();
  });
});
