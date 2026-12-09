import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter, useLocation } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { ProfilePage } from './ProfilePage';

const base = `${env.apiBaseUrl}/admin/v1`;

const EMPTY_PROFILE = {
  id: 'user-admin',
  username: null,
  nickname: '测试员',
  avatar: null,
  avatar_file_id: null,
  phone: '',
  email: null,
  dept_name: null,
  post_name: null,
  role_names: [],
  password_changed_time: '2025-10-01',
};

function SearchProbe() {
  const location = useLocation();
  return <span data-testid="location-search">{location.search}</span>;
}

function renderPage(entry = '/profile') {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        <ProfilePage />
        <SearchProbe />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('ProfilePage', () => {
  afterEach(() => {
    clearToken();
  });

  it('renders read-only profile details and the deletion deadline notice', async () => {
    setToken('mock-admin-token');
    renderPage();

    expect(await screen.findByText('个人中心')).toBeInTheDocument();
    expect(screen.getByText('查看你的账号资料和账号安全状态')).toBeInTheDocument();
    expect(screen.getByText('账号注销说明')).toBeInTheDocument();
    expect(screen.getByText('账号本人申请注销后，须在 15 个工作日内办完匿名化。')).toBeInTheDocument();

    expect(await screen.findByText('管理员')).toBeInTheDocument();
    expect(screen.getByText('13800000001')).toBeInTheDocument();
    expect(screen.getByText('admin@example.com')).toBeInTheDocument();
    expect(screen.getByText('这些资料当前只供查看。')).toBeInTheDocument();
    expect(screen.getByText('沙盒网络')).toBeInTheDocument();
    expect(screen.getByText('未分配岗位')).toBeInTheDocument();
    expect(screen.getByText('超级管理员')).toBeInTheDocument();
    expect(screen.getByText('登录账号、部门、岗位和角色由管理员维护。')).toBeInTheDocument();
  });

  it('does not render editing, upload, password-change, or export controls', async () => {
    setToken('mock-admin-token');
    const { container } = renderPage();
    await screen.findByText('管理员');

    expect(container.querySelector('input')).toBeNull();
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '更换头像' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '保存' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '修改密码' })).not.toBeInTheDocument();
    expect(screen.queryByText('新密码需要满足：')).not.toBeInTheDocument();
    expect(screen.queryByText(/导出/)).not.toBeInTheDocument();
  });

  it('shows the security tab as read-only security information', async () => {
    setToken('mock-admin-token');
    renderPage('/profile?tab=security');

    expect(await screen.findByText('登录密码')).toBeInTheDocument();
    expect(screen.getByText(/上次修改/)).toBeInTheDocument();
    expect(
      screen.getByText('这里只展示账号安全状态，当前不能在个人中心修改密码。'),
    ).toBeInTheDocument();
    expect(screen.getByText('如果无法登录，请联系管理员处理。')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '修改密码' })).not.toBeInTheDocument();
  });

  it('writes the active tab back to the tab query parameter', async () => {
    setToken('mock-admin-token');
    renderPage();
    await screen.findByText('管理员');

    await userEvent.click(screen.getByRole('tab', { name: '账号安全' }));

    await waitFor(() => {
      expect(screen.getByTestId('location-search')).toHaveTextContent('tab=security');
    });
  });

  it('keeps the devices tab hidden until that api exists', async () => {
    setToken('mock-admin-token');
    renderPage('/profile?tab=devices');

    expect(await screen.findByText('管理员')).toBeInTheDocument();
    expect(screen.queryByText('登录设备')).not.toBeInTheDocument();
    expect(screen.queryByText('MacBook Pro · Chrome')).not.toBeInTheDocument();
  });

  it('shows the loading state while the profile request is pending', async () => {
    setToken('mock-admin-token');
    let release = () => {};
    const gate = new Promise<void>((resolve) => {
      release = resolve;
    });
    server.use(
      http.get(`${base}/me/profile`, async () => {
        await gate;
        return HttpResponse.json({ code: 'OK', message: 'success', data: EMPTY_PROFILE });
      }),
    );
    const { container } = renderPage();

    expect(container.querySelector('.semi-skeleton')).not.toBeNull();
    release();
    expect(await screen.findByText('测试员')).toBeInTheDocument();
  });

  it('shows empty profile fields in place', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/me/profile`, () =>
        HttpResponse.json({ code: 'OK', message: 'success', data: EMPTY_PROFILE }),
      ),
    );
    renderPage();

    expect(await screen.findByText('测试员')).toBeInTheDocument();
    expect(screen.getAllByText('未填写').length).toBeGreaterThanOrEqual(2);
    expect(screen.getByText('没有单独的登录账号，用手机号登录')).toBeInTheDocument();
    expect(screen.getByText('未分配部门')).toBeInTheDocument();
    expect(screen.getByText('未分配岗位')).toBeInTheDocument();
    expect(screen.getByText('未分配角色')).toBeInTheDocument();
  });

  it('shows a plain-language error state with a retry action', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/me/profile`, () =>
        HttpResponse.json(
          { code: 'INTERNAL', message: 'x', request_id: 'r' },
          { status: 500 },
        ),
      ),
    );
    renderPage();

    expect(
      (await screen.findAllByText('系统出了点问题，请稍后再试')).length,
    ).toBeGreaterThan(0);
    expect(screen.getAllByRole('button', { name: '重试' }).length).toBeGreaterThan(0);
  });


  it('shows the no-permission state when the profile request is forbidden', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(`${base}/me/profile`, () =>
        HttpResponse.json(
          { code: 'PERMISSION_DENIED', message: '没有权限', request_id: 'r' },
          { status: 403 },
        ),
      ),
    );
    renderPage();

    expect((await screen.findAllByText('没有权限')).length).toBeGreaterThan(0);
  });
});
