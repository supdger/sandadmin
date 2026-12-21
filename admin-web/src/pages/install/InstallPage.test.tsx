import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import {
  getEnvironmentCheck,
  getInstallStatus,
  installSystem,
  testDatabase,
} from '@/api/install';
import { AdminApiError } from '@/lib/adminClient';
import InstallPage from './InstallPage';

vi.mock('@/api/install', () => ({
  getInstallStatus: vi.fn(),
  getEnvironmentCheck: vi.fn(),
  testDatabase: vi.fn(),
  installSystem: vi.fn(),
}));

const mockedStatus = vi.mocked(getInstallStatus);
const mockedEnvCheck = vi.mocked(getEnvironmentCheck);
const mockedTestDatabase = vi.mocked(testDatabase);
const mockedInstall = vi.mocked(installSystem);

const TEST_TOKEN = 'a'.repeat(64);

function renderInstall() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  const router = createMemoryRouter(
    [
      { path: '/install', element: <InstallPage /> },
      { path: '/login', element: <div>登录页占位</div> },
    ],
    { initialEntries: ['/install'] },
  );
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return router;
}

async function walkToFormStep() {
  const user = userEvent.setup();
  await screen.findByText('PHP 版本');
  await user.click(screen.getByRole('button', { name: '下一步' }));
  await screen.findByText('数据库');
  return user;
}

async function fillValidForm(user: ReturnType<typeof userEvent.setup>) {
  await user.type(screen.getByPlaceholderText('从启动终端或 server/runtime/setup.token 复制'), TEST_TOKEN);
  await user.type(screen.getByPlaceholderText('11 位手机号'), '13900001111');
  await user.type(screen.getByPlaceholderText('比如 系统管理员'), '系统管理员');
  await user.type(screen.getByPlaceholderText('至少 12 位，含字母和数字'), 'StrongAdmin9876');
  await user.type(screen.getByPlaceholderText('请再输入一次密码'), 'StrongAdmin9876');
}

function backendError(message: string, code = 'DB_CONNECTION_FAILED'): AdminApiError {
  return new AdminApiError({
    code,
    message,
    httpStatus: 422,
    method: 'POST',
    url: '/api/setup/test-db',
    system: false,
  });
}

describe('InstallPage', () => {
  beforeEach(() => {
    vi.clearAllMocks();
    mockedStatus.mockResolvedValue({ installed: false, lock_exists: false, admin_exists: false });
    mockedEnvCheck.mockResolvedValue({
      passed: true,
      items: [
        { key: 'php_version', name: 'PHP 版本', ok: true, detail: '当前 8.4，符合要求' },
        { key: 'runtime_writable', name: '运行目录可写', ok: true, detail: '可以写入' },
      ],
    });
    mockedTestDatabase.mockResolvedValue({
      ok: true,
      driver: 'pgsql',
      server_version: '15.8',
      message: '数据库连接成功',
    });
    mockedInstall.mockResolvedValue({
      installed: true,
      admin_user_id: 1,
      reload_signaled: true,
      message: '安装完成',
    });
  });

  it('已安装时自动去登录页', async () => {
    mockedStatus.mockResolvedValue({ installed: true, lock_exists: true, admin_exists: true });
    const router = renderInstall();

    await waitFor(() => expect(router.state.location.pathname).toBe('/login'));
  });

  it('环境全绿后才能进入填写信息', async () => {
    renderInstall();

    await screen.findByText('PHP 版本');
    expect(screen.getByText('环境都就绪了，可以继续。')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '下一步' })).toBeEnabled();
  });

  it('环境有失败项时不能下一步', async () => {
    mockedEnvCheck.mockResolvedValue({
      passed: false,
      items: [
        { key: 'php_version', name: 'PHP 版本', ok: false, detail: '当前 8.3，需要 8.4' },
      ],
    });
    renderInstall();

    await screen.findByText('PHP 版本');
    expect(screen.getByRole('button', { name: '下一步' })).toBeDisabled();
    expect(screen.getByText('有环境项目没通过，请按提示处理后再继续。')).toBeInTheDocument();
  });

  it('不暴露服务器 TLS 路径输入框，填好令牌与信息并测试连接后才能到完成安装', async () => {
    renderInstall();
    const user = await walkToFormStep();

    expect(screen.queryByPlaceholderText('比如 /etc/ssl/certs/db-ca.pem')).not.toBeInTheDocument();
    const next = screen.getByRole('button', { name: '下一步' });
    expect(next).toBeDisabled();
    await fillValidForm(user);
    expect(next).toBeDisabled();

    await user.click(screen.getByRole('button', { name: '测试连接' }));
    expect(await screen.findByText('连接成功：pgsql 15.8')).toBeInTheDocument();
    expect(mockedTestDatabase).toHaveBeenCalledWith(
      expect.objectContaining({
        db_type: 'pgsql',
        db_host: '127.0.0.1',
      }),
      TEST_TOKEN,
    );
    await waitFor(() => expect(next).toBeEnabled());
    await user.click(next);

    expect(await screen.findByText('点击开始安装后请不要关闭页面。', { exact: false })).toBeInTheDocument();
    expect(screen.getByText('PostgreSQL')).toBeInTheDocument();
    expect(screen.getByText('127.0.0.1:5432')).toBeInTheDocument();
  });

  it('数据库连接失败时给出后端中文原因', async () => {
    mockedTestDatabase.mockRejectedValue(backendError('数据库连不上，请检查主机和账号'));
    renderInstall();
    const user = await walkToFormStep();
    await fillValidForm(user);

    await user.click(screen.getByRole('button', { name: '测试连接' }));

    expect(await screen.findByText('数据库连不上，请检查主机和账号')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '下一步' })).toBeDisabled();
  });

  it('密码少于 12 位或两次不一样或站点地址非法时不能继续', async () => {
    renderInstall();
    const user = await walkToFormStep();

    const originInput = screen.getByPlaceholderText('例如 https://admin.example.com');
    await user.clear(originInput);
    await user.type(originInput, 'https://admin.example.com/bad');
    expect(screen.getByText('请填写完整协议和域名（如 https://admin.example.com），不要带路径')).toBeInTheDocument();

    await user.type(screen.getByPlaceholderText('11 位手机号'), '13900001111');
    await user.type(screen.getByPlaceholderText('比如 系统管理员'), '系统管理员');
    await user.type(screen.getByPlaceholderText('至少 12 位，含字母和数字'), 'Abcdef12345');
    await user.type(screen.getByPlaceholderText('请再输入一次密码'), 'Abcdef12345');
    expect(screen.getByText('密码至少 12 位，要同时有字母和数字')).toBeInTheDocument();

    await user.clear(screen.getByPlaceholderText('至少 12 位，含字母和数字'));
    await user.clear(screen.getByPlaceholderText('请再输入一次密码'));
    await user.type(screen.getByPlaceholderText('至少 12 位，含字母和数字'), 'StrongAdmin9876');
    await user.type(screen.getByPlaceholderText('请再输入一次密码'), 'StrongAdmin9877');
    expect(screen.getByText('两次输入的密码不一样')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '下一步' })).toBeDisabled();
  });

  it('一键安装显式提交 site_origin 与一次性令牌并自动去登录页', async () => {
    const router = renderInstall();
    const user = await walkToFormStep();
    await fillValidForm(user);
    const originInput = screen.getByPlaceholderText('例如 https://admin.example.com');
    await user.clear(originInput);
    await user.type(originInput, 'https://admin.example.com');

    await user.click(screen.getByRole('button', { name: '测试连接' }));
    await screen.findByText('连接成功：pgsql 15.8');
    await user.click(screen.getByRole('button', { name: '下一步' }));
    await user.click(await screen.findByRole('button', { name: '开始安装' }));

    expect(await screen.findByText('安装完成')).toBeInTheDocument();
    expect(mockedInstall).toHaveBeenCalledWith(
      expect.objectContaining({
        site_origin: 'https://admin.example.com',
        db_type: 'pgsql',
        db_host: '127.0.0.1',
        db_port: '5432',
        admin_username: 'admin',
        admin_phone: '13900001111',
        admin_password: 'StrongAdmin9876',
      }),
      TEST_TOKEN,
    );
    await waitFor(() => expect(router.state.location.pathname).toBe('/login'), { timeout: 3000 });
  });

  it('不能自动重载时明确提示先重启服务', async () => {
    mockedInstall.mockResolvedValue({
      installed: true,
      admin_user_id: 1,
      reload_signaled: false,
      message: '安装完成，请重新加载后台服务后登录',
    });
    renderInstall();
    const user = await walkToFormStep();
    await fillValidForm(user);
    await user.click(screen.getByRole('button', { name: '测试连接' }));
    await screen.findByText('连接成功：pgsql 15.8');
    await user.click(screen.getByRole('button', { name: '下一步' }));
    await user.click(await screen.findByRole('button', { name: '开始安装' }));

    expect(await screen.findByText('安装完成，还需重启服务')).toBeInTheDocument();
    expect(screen.getByText('安装完成，请重新加载后台服务后登录')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '我已重启，去登录' })).toBeInTheDocument();
  });

  it('安装失败时显示原因并允许重试', async () => {
    mockedInstall.mockRejectedValue(backendError('已有安装正在进行，请稍等片刻后再试', 'SETUP_IN_PROGRESS'));
    renderInstall();
    const user = await walkToFormStep();
    await fillValidForm(user);
    await user.click(screen.getByRole('button', { name: '测试连接' }));
    await screen.findByText('连接成功：pgsql 15.8');
    await user.click(screen.getByRole('button', { name: '下一步' }));
    await user.click(await screen.findByRole('button', { name: '开始安装' }));

    expect(await screen.findByText('已有安装正在进行，请稍等片刻后再试')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重新安装' })).toBeInTheDocument();
  });

  it('安装中断后凭有效令牌可恢复查询状态、环境检查并完成安装', async () => {
    mockedStatus.mockImplementation(async (token?: string) => {
      if (token !== TEST_TOKEN) {
        throw new AdminApiError({
          code: 'SETUP_TOKEN_INVALID',
          message: '一次性安装令牌无效或缺失',
          httpStatus: 403,
          method: 'GET',
          url: '/api/setup/status',
          system: false,
        });
      }
      return { installed: false, lock_exists: false, admin_exists: false };
    });
    mockedEnvCheck.mockImplementation(async (token?: string) => {
      if (token !== TEST_TOKEN) {
        throw new AdminApiError({
          code: 'SETUP_TOKEN_INVALID',
          message: '一次性安装令牌无效或缺失',
          httpStatus: 403,
          method: 'GET',
          url: '/api/setup/env-check',
          system: false,
        });
      }
      return {
        passed: true,
        items: [{ key: 'php_version', name: 'PHP 版本', ok: true, detail: '当前 8.4，符合要求' }],
      };
    });

    const router = renderInstall();
    const user = userEvent.setup();

    expect(await screen.findByText('继续未完成的安装')).toBeInTheDocument();
    await user.type(screen.getByPlaceholderText('从启动终端或 server/runtime/setup.token 复制'), TEST_TOKEN);
    await user.click(screen.getByRole('button', { name: '验证令牌并继续' }));

    await screen.findByText('PHP 版本');
    expect(mockedStatus).toHaveBeenCalledWith(TEST_TOKEN);
    expect(mockedEnvCheck).toHaveBeenCalledWith(TEST_TOKEN);

    await user.click(screen.getByRole('button', { name: '下一步' }));
    await screen.findByText('数据库');
    // 令牌已在恢复阶段填好，无需重复输入；补齐管理员信息即可继续完成安装
    await user.type(screen.getByPlaceholderText('11 位手机号'), '13900001111');
    await user.type(screen.getByPlaceholderText('比如 系统管理员'), '系统管理员');
    await user.type(screen.getByPlaceholderText('至少 12 位，含字母和数字'), 'StrongAdmin9876');
    await user.type(screen.getByPlaceholderText('请再输入一次密码'), 'StrongAdmin9876');

    await user.click(screen.getByRole('button', { name: '测试连接' }));
    await screen.findByText('连接成功：pgsql 15.8');
    await user.click(screen.getByRole('button', { name: '下一步' }));
    await user.click(await screen.findByRole('button', { name: '开始安装' }));

    expect(await screen.findByText('安装完成')).toBeInTheDocument();
    expect(mockedInstall).toHaveBeenCalledWith(
      expect.objectContaining({
        admin_username: 'admin',
        admin_phone: '13900001111',
      }),
      TEST_TOKEN,
    );
    await waitFor(() => expect(router.state.location.pathname).toBe('/login'), { timeout: 3000 });
  });
});
