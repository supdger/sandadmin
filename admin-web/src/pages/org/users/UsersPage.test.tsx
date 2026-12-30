import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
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

  it('does not reopen a local confirmation after sudo is required', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    let updateCalls = 0;
    server.use(
      http.put('/api/admin/v1/users/:userId', () => {
        updateCalls += 1;
        return HttpResponse.json(
          { code: 'SUDO_REQUIRED', message: '这项高危操作需要先完成二次验证', request_id: 'test' },
          { status: 403 },
        );
      }),
    );
    renderPage();

    const row = (await screen.findByText('张伟')).closest('tr')!;
    await user.click(within(row).getByRole('button', { name: '编辑' }));
    await screen.findByDisplayValue('张伟');
    await user.click(screen.getByRole('button', { name: '保存' }));

    await waitFor(() => expect(updateCalls).toBe(1));
    expect(screen.queryByText('确认调整高权限角色吗？')).not.toBeInTheDocument();
  });

  it('新建用户要先确认授权，再携带确认标记', async () => {
    setToken('mock-admin-token');
    const user = userEvent.setup();
    let body: Record<string, unknown> | undefined;
    let createCalls = 0;
    server.use(
      http.post('/api/admin/v1/users', async ({ request }) => {
        createCalls += 1;
        body = (await request.json()) as Record<string, unknown>;
        return HttpResponse.json(
          { code: 'SUDO_REQUIRED', message: '这项高危操作需要先完成二次验证', request_id: 'test' },
          { status: 403 },
        );
      }),
    );
    renderPage('/system/user?dept_id=dept-2');

    await user.click(await screen.findByRole('button', { name: /添加用户/ }));
    const sheet = await screen.findByRole('dialog');
    await user.type(within(sheet).getByRole('textbox', { name: /姓名/ }), '新同事');
    await user.type(within(sheet).getByRole('textbox', { name: /手机号/ }), '13900000001');
    await user.type(sheet.querySelector('input[type="password"]') as HTMLInputElement, 'temp-pass-1');
    await user.click(within(sheet).getByText('角色', { selector: 'label *, label' }).closest('.semi-form-field')!.querySelector('.semi-select')!);
    await user.click((await screen.findAllByText('超级管理员')).at(-1)!);
    await user.click(within(sheet).getByRole('button', { name: /创\s?建/ }));

    expect(await screen.findByText('确认创建并授予角色吗？')).toBeInTheDocument();
    expect(createCalls).toBe(0);
    await user.click(screen.getByText('确认创建'));
    await waitFor(() => expect(body?.confirm).toBe(true));
    expect(createCalls).toBe(1);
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
