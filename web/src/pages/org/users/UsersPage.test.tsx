import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { UsersPage } from './UsersPage';
import { canUseOrdinaryRole } from './ordinaryRole';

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

  it('renders the ordinary-account columns, roles, two-factor state and status', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    // 状态列与状态筛选共用「用户状态」字典口径：启用中账号显示「正常」，停用账号显示「冻结」。
    expect((await screen.findAllByText('正常')).length).toBeGreaterThan(0);
    expect(screen.getAllByText('冻结').length).toBeGreaterThan(0);
    // 普通账号表格不展示手机号；姓名与登录名、部门岗位、双因素在同一行结构里。
    expect(screen.getByText('姓名')).toBeInTheDocument();
    expect(screen.getByText('登录名')).toBeInTheDocument();
    expect(screen.getByText('所属部门与岗位')).toBeInTheDocument();
    expect(screen.getByText('分配角色')).toBeInTheDocument();
    expect(screen.getByText('双因素状态')).toBeInTheDocument();
    expect(screen.getByText('最近进入时间')).toBeInTheDocument();
    expect(screen.queryByText('13810000000')).not.toBeInTheDocument();
    expect(screen.queryByText('手机')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /新建账号/ })).toBeInTheDocument();
  });


  it('普通角色过滤排除系统、超管和带高危标记的角色', () => {
    expect(canUseOrdinaryRole({ is_system: false, is_super: false, is_high_risk: false })).toBe(true);
    expect(canUseOrdinaryRole({ is_system: true, is_super: false, is_high_risk: true })).toBe(false);
    expect(canUseOrdinaryRole({ is_system: false, is_super: true, is_high_risk: true })).toBe(false);
    expect(canUseOrdinaryRole({ is_system: false, is_super: false, is_high_risk: true })).toBe(false);
  });

  it('状态筛选的选项来自「用户状态」字典', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    const placeholder = screen.getByText('全部状态');
    const select = placeholder.closest('.semi-select');
    expect(select).not.toBeNull();
    await userEvent.click(select as HTMLElement);
    // 字典组的三项都在；不是硬编码的「已启用/已停用」。
    const options = await screen.findAllByText('已注销');
    expect(options.length).toBeGreaterThan(0);
    expect(document.body.querySelector('.semi-select-option-list')?.textContent).toContain('正常');
    expect(document.body.querySelector('.semi-select-option-list')?.textContent).toContain('冻结');
    expect(document.body.querySelector('.semi-select-option-list')?.textContent).not.toContain('已启用');
  });

  it('按字典存储值筛选状态：冻结只剩停用账号，已注销为空但不报错', async () => {
    setToken('mock-admin-token');
    const { unmount } = renderPage('/system/user?status=disabled');

    expect(await screen.findByText('李芳')).toBeInTheDocument();
    expect((await screen.findAllByText('冻结')).length).toBeGreaterThan(0);
    expect(screen.queryByText('正常')).not.toBeInTheDocument();
    unmount();

    renderPage('/system/user?status=cancelled');
    expect(await screen.findByText('没有找到符合条件的用户')).toBeInTheDocument();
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
    expect(screen.queryByRole('button', { name: /新建账号/ })).not.toBeInTheDocument();
  });
});
