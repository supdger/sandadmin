import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { UsersPage } from './UsersPage';

function renderPage(initialEntry = '/system/user') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <UsersPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('UsersPage', () => {
  afterEach(() => {
    clearToken();
  });

  it('renders the user list with masked phone, roles and status', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    expect(screen.getAllByText('已启用').length).toBeGreaterThan(0);
    expect(screen.getAllByText('已停用').length).toBeGreaterThan(0);
    // 手机号必须脱敏展示。
    expect(screen.queryByText('13810000000')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /添加用户/ })).toBeInTheDocument();
  });

  it('shows the filtered empty state for a keyword with no matches', async () => {
    setToken('mock-admin-token');
    renderPage('/system/user?keyword=%E8%BF%90%E8%90%A5');

    expect(await screen.findByText('没有找到符合条件的用户')).toBeInTheDocument();
    // 筛选栏和空态各有一个「清空筛选条件」。
    expect(screen.getAllByRole('button', { name: /清空筛选条件/ }).length).toBeGreaterThan(0);
  });

  it('renders the system error state with retry for backend failures', async () => {
    setToken('mock-admin-token');
    renderPage('/system/user?keyword=__error__');

    expect(await screen.findByText('用户列表没能加载出来')).toBeInTheDocument();
    expect(screen.getByText(/系统出了点问题/)).toBeInTheDocument();
  });

  it('hides write actions for view-only accounts', async () => {
    setToken('mock-viewer-token');
    renderPage();

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /添加用户/ })).not.toBeInTheDocument();
  });

  it('当前登录的超管不能被勾选批量操作', async () => {
    setToken('mock-admin-token');
    renderPage();

    const adminRow = (await screen.findByText('管理员')).closest('tr')!;
    const normalRow = screen.getByText('张伟').closest('tr')!;
    expect(within(adminRow).getByRole('checkbox')).toBeDisabled();
    expect(within(normalRow).getByRole('checkbox')).not.toBeDisabled();
  });

  it('筛选变化后，旧的批量选择不会悄悄恢复', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    renderPage();

    const normalRow = (await screen.findByText('张伟')).closest('tr')!;
    await user.click(within(normalRow).getByRole('checkbox'));
    expect(screen.getByText('已选 1 人')).toBeInTheDocument();

    await user.type(screen.getByPlaceholderText('搜姓名、手机或登录账号'), '运营');
    // CI 机器负载高时，逐键输入触发的前端查询与渲染可能超过 findBy 默认 1s 上限，
    // 这里放宽到 10s，只是等得久一点，不改变断言本身。
    expect(await screen.findByText('没有找到符合条件的用户', undefined, { timeout: 10000 })).toBeInTheDocument();
    await user.click(screen.getAllByRole('button', { name: /清空筛选条件/ })[0]);

    expect(await screen.findByText('张伟', undefined, { timeout: 10000 })).toBeInTheDocument();
    expect(screen.queryByText('已选 1 人')).not.toBeInTheDocument();
    const restoredRow = screen.getByText('张伟').closest('tr')!;
    expect(within(restoredRow).getByRole('checkbox')).not.toBeChecked();
  });
});
