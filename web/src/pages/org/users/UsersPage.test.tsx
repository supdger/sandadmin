import '@douyinfe/semi-ui/react19-adapter';

import { useEffect } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { createDictItem } from '@/api/v1/dict';
import { hydrateParams } from '@/mocks/handlers/adminParams';
import { mockUsers, resetV1Mock } from '@/mocks/handlers/_v1data';
import { UsersPage } from './UsersPage';
import { canUseOrdinaryRole } from './ordinaryRole';

let currentSearch = '';

function LocationProbe() {
  const { search } = useLocation();
  useEffect(() => {
    currentSearch = search;
  }, [search]);
  return null;
}

function renderPage(initialEntry = '/system/user') {
  currentSearch = '';
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[initialEntry]}>
        <UsersPage />
        <LocationProbe />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function statusFilter(): HTMLElement {
  const group = document.querySelector('[aria-label="账号状态"]');
  expect(group).not.toBeNull();
  return group as HTMLElement;
}

function usersTable(): HTMLElement {
  const table = document.querySelector('.semi-table-tbody');
  expect(table).not.toBeNull();
  return table as HTMLElement;
}

describe('UsersPage', () => {
  afterEach(() => {
    clearToken();
    resetV1Mock();
  });

  it('renders the ordinary-account columns, roles, two-factor state and status', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    // 状态列与状态筛选共用「用户状态」字典口径：启用中账号显示「已启用」，停用账号显示「已停用」。
    expect((await screen.findAllByText('已启用')).length).toBeGreaterThan(0);
    expect(screen.getAllByText('已停用').length).toBeGreaterThan(0);
    // 普通账号表格不展示手机号；姓名与登录名、部门岗位、双因素在同一行结构里。
    expect(screen.getByText('姓名')).toBeInTheDocument();
    expect(screen.getByText('登录名')).toBeInTheDocument();
    expect(screen.getByText('所属部门与岗位')).toBeInTheDocument();
    expect(screen.getByText('分配角色')).toBeInTheDocument();
    expect(screen.getByText('双因素状态')).toBeInTheDocument();
    expect(screen.getByText('最近进入时间')).toBeInTheDocument();
    expect(screen.getByPlaceholderText('最近进入日期')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '刷新' })).toBeInTheDocument();
    expect(screen.getByText('共 28 条')).toBeInTheDocument();
    expect(screen.queryByText('13810000000')).not.toBeInTheDocument();
    expect(screen.queryByText('手机')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /新建账号/ })).toBeInTheDocument();
  });

  it('1280 宽默认展开部门栏，仍可手动收起', async () => {
    const originalWidth = window.innerWidth;
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 1280 });
    try {
      setToken('mock-admin-token');
      renderPage();

      expect(await screen.findByRole('button', { name: '收起部门栏' })).toBeInTheDocument();
      expect(screen.getByPlaceholderText('搜部门名称')).toBeInTheDocument();

      await userEvent.click(screen.getByRole('button', { name: '收起部门栏' }));
      expect(screen.getByRole('button', { name: '显示部门栏' })).toBeInTheDocument();
      expect(screen.queryByPlaceholderText('搜部门名称')).not.toBeInTheDocument();
    } finally {
      Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: originalWidth });
    }
  });

  it('普通角色过滤排除系统、超管和带高危标记的角色', () => {
    expect(canUseOrdinaryRole({ is_system: false, is_super: false, is_high_risk: false })).toBe(true);
    expect(canUseOrdinaryRole({ is_system: true, is_super: false, is_high_risk: true })).toBe(false);
    expect(canUseOrdinaryRole({ is_system: false, is_super: true, is_high_risk: true })).toBe(false);
    expect(canUseOrdinaryRole({ is_system: false, is_super: false, is_high_risk: true })).toBe(false);
  });

  it('新建账号抽屉与表格列一样叫姓名', async () => {
    setToken('mock-admin-token');
    renderPage();

    await userEvent.click(await screen.findByRole('button', { name: /新建账号/ }));
    await waitFor(() => expect(screen.getAllByText('姓名').length).toBeGreaterThan(1));
    expect(screen.queryByText('称呼')).not.toBeInTheDocument();
  });

  it('左侧部门树标注已停用部门', async () => {
    const originalWidth = window.innerWidth;
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 1280 });
    try {
      setToken('mock-admin-token');
      renderPage();

      expect(await screen.findByText('运营部（已停用）')).toBeInTheDocument();
    } finally {
      Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: originalWidth });
    }
  });

  it('新建账号主部门可选择已停用部门', async () => {
    setToken('mock-admin-token');
    renderPage();

    await userEvent.click(await screen.findByRole('button', { name: /新建账号/ }));
    const deptField = screen.getByText('主部门').closest('.semi-form-field');
    expect(deptField).not.toBeNull();
    const trigger = deptField!.querySelector('.semi-tree-select');
    expect(trigger).not.toBeNull();
    await userEvent.click(trigger as HTMLElement);

    const popover = document.querySelector('.semi-tree-select-popover');
    expect(popover).not.toBeNull();
    await userEvent.click(within(popover as HTMLElement).getByRole('button', { name: 'Collapse the tree item' }));
    await userEvent.click(within(popover as HTMLElement).getByText('运营部'));
    await waitFor(() => {
      expect(within(deptField as HTMLElement).getByText('运营部')).toBeInTheDocument();
    });
  });

  it('状态分段固定全部、已启用、已停用三枚并使用「用户状态」字典', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    await waitFor(() => expect(within(statusFilter()).getByText('已启用')).toBeInTheDocument());
    expect(within(statusFilter()).getByText('全部')).toBeInTheDocument();
    expect(within(statusFilter()).getByText('已停用')).toBeInTheDocument();
    expect(within(statusFilter()).queryByText('已注销')).not.toBeInTheDocument();
    expect(within(statusFilter()).getAllByRole('radio')).toHaveLength(3);

    await userEvent.click(within(statusFilter()).getByText('已停用'));
    expect(await screen.findByText('李芳')).toBeInTheDocument();
    expect(screen.queryByText('张伟')).not.toBeInTheDocument();
    await waitFor(() => expect(currentSearch).toContain('status=disabled'));

    await userEvent.click(within(statusFilter()).getByText('已启用'));
    expect(await screen.findByText('张伟')).toBeInTheDocument();
    expect(screen.queryByText('李芳')).not.toBeInTheDocument();
    await waitFor(() => expect(currentSearch).toContain('status=enabled'));

    await userEvent.click(within(statusFilter()).getByText('全部'));
    expect(await screen.findByText('张伟')).toBeInTheDocument();
    expect(await screen.findByText('李芳')).toBeInTheDocument();
    await waitFor(() => expect(currentSearch).not.toContain('status='));
  });

  it('新增「用户状态」字典项不会进入日常三枚分段，但状态列按字典显示', async () => {
    setToken('mock-admin-token');
    const customItem = await createDictItem('dict-type-2', { label: '试用状态' });
    const seed = mockUsers.find((user) => user.status === 'enabled');
    expect(seed).toBeTruthy();
    mockUsers.unshift({
      ...seed!,
      id: 'u-custom-state-test',
      username: 'custom_state_user',
      nickname: '试用成员',
      status: customItem.value,
      last_login_time: null,
    });
    const first = renderPage();

    expect(await screen.findByText('试用成员')).toBeInTheDocument();
    expect(await within(usersTable()).findByText('试用状态')).toBeInTheDocument();
    await waitFor(() => expect(within(statusFilter()).getByText('已启用')).toBeInTheDocument());
    expect(within(statusFilter()).queryByText('试用状态')).not.toBeInTheDocument();
    expect(within(statusFilter()).getAllByRole('radio')).toHaveLength(3);
    first.unmount();

    renderPage();
    await waitFor(() => expect(within(statusFilter()).getByText('已启用')).toBeInTheDocument());
    expect(within(statusFilter()).queryByText('试用状态')).not.toBeInTheDocument();
    expect(within(statusFilter()).getAllByRole('radio')).toHaveLength(3);
  });

  it('账号状态命中已停用字典项时状态列仍显示字典文案', async () => {
    setToken('mock-admin-token');
    const disabledItem = await createDictItem('dict-type-2', { label: '封存状态', status: 'disabled' });
    const seed = mockUsers.find((user) => user.status === 'enabled');
    expect(seed).toBeTruthy();
    mockUsers.unshift({
      ...seed!,
      id: 'u-disabled-dict-state-test',
      username: 'disabled_dict_user',
      nickname: '封存成员',
      status: disabledItem.value,
      last_login_time: null,
    });
    renderPage();

    expect(await screen.findByText('封存成员')).toBeInTheDocument();
    expect(await within(usersTable()).findByText('封存状态')).toBeInTheDocument();
    expect(within(statusFilter()).queryByText('封存状态')).not.toBeInTheDocument();
    expect(within(statusFilter()).getAllByRole('radio')).toHaveLength(3);
  });

  it('地址里的 status=all 按全部账号查询，停用处只留已停用账号', async () => {
    setToken('mock-admin-token');
    const { unmount } = renderPage('/system/user?status=all');

    expect(await screen.findByText('张伟')).toBeInTheDocument();
    expect(await screen.findByText('李芳')).toBeInTheDocument();
    unmount();

    renderPage('/system/user?status=disabled');
    expect(await screen.findByText('李芳')).toBeInTheDocument();
    await waitFor(() => expect(within(usersTable()).getAllByText('已停用').length).toBeGreaterThan(0));
    expect(within(usersTable()).queryByText('已启用')).not.toBeInTheDocument();
  });

  it('状态列按字典显示已注销账号，全部里可见但不进入日常分段', async () => {
    setToken('mock-admin-token');
    const seed = mockUsers.find((user) => user.status === 'enabled');
    expect(seed).toBeTruthy();
    mockUsers.unshift({
      ...seed!,
      id: 'u-cancelled-test',
      username: 'cancelled_user',
      nickname: '注销成员',
      status: 'cancelled',
      last_login_time: null,
    });
    renderPage();

    expect(await screen.findByText('注销成员')).toBeInTheDocument();
    expect(await within(usersTable()).findByText('已注销')).toBeInTheDocument();
    await waitFor(() => expect(within(statusFilter()).getByText('已启用')).toBeInTheDocument());
    expect(within(statusFilter()).queryByText('已注销')).not.toBeInTheDocument();
    expect(within(statusFilter()).getAllByRole('radio')).toHaveLength(3);
  });

  it('列表默认每页条数参数会真实改变账号分页', async () => {
    window.localStorage.setItem(
      'sandadmin.mock.v1.params',
      JSON.stringify([
        {
          key: 'default_page_size',
          name: '列表默认每页条数',
          description: '普通列表第一次打开时每页显示多少条',
          input_kind: 'number',
          value: 10,
          min: 10,
          max: 100,
          unit: '条',
          update_time: '2026-01-05T09:30:00+08:00',
        },
      ]),
    );
    hydrateParams();
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('共 28 条')).toBeInTheDocument();
    expect(document.querySelectorAll('.semi-table-tbody tr')).toHaveLength(10);
  });

  it('最近进入日期筛选会传给列表查询', async () => {
    setToken('mock-admin-token');
    renderPage('/system/user?last_login_date=2026-06-10');

    expect(await screen.findByText('管理员')).toBeInTheDocument();
    expect(screen.queryByText('张三')).not.toBeInTheDocument();
    expect(screen.getByText('共 1 条')).toBeInTheDocument();
  });

  it('shows the filtered empty state for a keyword with no matches', async () => {
    setToken('mock-admin-token');
    renderPage('/system/user?keyword=%E8%BF%90%E8%90%A5');

    expect(await screen.findByText('没有找到符合条件的后台成员')).toBeInTheDocument();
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
