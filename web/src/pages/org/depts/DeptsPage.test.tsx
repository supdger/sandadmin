import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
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

  it('DEPT-T1 非空部门树显示唯一总数底栏且无分页控件', async () => {
    setToken('mock-admin-token');
    const { container } = renderPage();

    expect(await screen.findByText('共 7 条')).toBeInTheDocument();
    expect(screen.getAllByText('共 7 条')).toHaveLength(1);
    expect(container.querySelector('.semi-pagination')).toBeNull();
  });

  it('DEPT-T2 关键词命中一个部门时总数只算当前响应树', async () => {
    setToken('mock-admin-token');
    const { container } = renderPage('/system/dept?keyword=沙盒');

    expect(await screen.findByText('共 1 条')).toBeInTheDocument();
    expect(screen.queryByText('技术部')).not.toBeInTheDocument();
    expect(container.querySelector('.semi-pagination')).toBeNull();
  });

  it('DEPT-T3 状态过滤保留的必要祖先也计入总数', async () => {
    setToken('mock-admin-token');
    const { container } = renderPage('/system/dept?status=disabled');

    expect(await screen.findByText('运营部')).toBeInTheDocument();
    expect(await screen.findByText('共 2 条')).toBeInTheDocument();
    expect(container.querySelector('.semi-pagination')).toBeNull();
  });

  it('DEPT-T4 无结果时保留空态且不显示共 0 条或分页控件', async () => {
    setToken('mock-admin-token');
    const { container } = renderPage('/system/dept?keyword=不存在');

    expect(await screen.findByText('没有找到符合条件的部门')).toBeInTheDocument();
    await waitFor(() => {
      expect(screen.queryByText('共 0 条')).not.toBeInTheDocument();
    });
    expect(container.querySelector('.semi-pagination')).toBeNull();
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
