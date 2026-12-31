import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import type { PluginMarketItem, PluginsOverview } from '@/api/v1/plugins';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { resetLifecycleMock } from '@/mocks/handlers/lifecycle';
import { resetV1Mock } from '@/mocks/handlers/_v1data';
import { SudoPromptModal } from '@/components/layout/SudoPromptModal';
import { bindGlobalEvents } from '@/app/globalEvents';
import { PluginsPage } from './PluginsPage';

const v1 = `${env.apiBaseUrl}/admin/v1`;
const HASH = 'a'.repeat(64);

function ok<T>(data: T) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test' });
}

function fail(status: number, code: string, message: string) {
  return HttpResponse.json({ code, message, request_id: 'test' }, { status });
}

function plugin(partial: Partial<PluginMarketItem> & Pick<PluginMarketItem, 'code' | 'name'>): PluginMarketItem {
  return {
    id: `plugin-${partial.code}`,
    version: '1.0.0',
    state: 'uninstalled',
    derived_state: 'ready',
    task_state: null,
    rolled_back: false,
    signature_verified: true,
    description: null,
    provides: null,
    install_time: null,
    latest_version: '1.0.0',
    installed: false,
    upgrade_available: false,
    databases: ['pgsql', 'mysql'],
    ...partial,
  };
}

function runtimeManifest(items: PluginMarketItem[]) {
  return {
    assembly_release_id: 'release-1',
    assembly_sha256: HASH,
    state_version: 7,
    authz_version: 3,
    generated_time: '2026-12-21T00:00:00+08:00',
    plugins: items
      .filter((item) => item.installed)
      .map((item) => ({
        app: item.code,
        version: item.version,
        state: item.state === 'installed' ? 'enabled' : item.state,
        derived_state: item.derived_state ?? 'ready',
        state_version: item.state_version ?? 7,
        route_prefix: `/api/admin/v1/plugin/${item.code}/`,
        frontend_route_prefix: `/plugin/${item.code}/`,
        frontend_entry: item.provides ? item.code : null,
        menu_keys: [],
        extension_slots: [],
        active_release_id: 'release-1',
      })),
  };
}

function mockPluginApi(items: PluginMarketItem[], overviewPatch?: Partial<PluginsOverview>) {
  const overview: PluginsOverview = {
    compiled: false,
    package_ops_enabled: true,
    signature_required: true,
    database_driver: 'mysql',
    database_version: '8.4',
    state_version: 7,
    ...overviewPatch,
  };
  server.use(
    http.get(`${v1}/plugins/runtime`, () => ok(runtimeManifest(items))),
    http.get(`${v1}/plugins/overview`, () => ok(overview)),
    http.get(`${v1}/plugins/market`, () => ok({ items })),
    http.get(`${v1}/plugins/installed`, () => ok({ items: items.filter((item) => item.installed) })),
    ...items.map((item) =>
      http.get(`${v1}/plugins/${item.code}`, () => ok(item)),
    ),
  );
}

function lifecycleResponse(patch?: Record<string, unknown>) {
  return {
    id: 'req-1',
    kind: 'plugin_install',
    target_code: 'stats',
    source: 'official',
    from_version: null,
    to_version: '2.1.0',
    purge_data: false,
    items: null,
    state: 'succeeded',
    stage: '完成',
    stage_key: null,
    progress: 100,
    rolled_back: false,
    error_code: null,
    error_message: null,
    create_time: '2026-12-21T00:00:00+08:00',
    start_time: '2026-12-21T00:00:01+08:00',
    finish_time: '2026-12-21T00:00:02+08:00',
    ...patch,
  };
}

function mockLifecycle(patch?: Record<string, unknown>) {
  server.use(
    http.get(`${v1}/lifecycle-requests/:requestId`, () => ok(lifecycleResponse(patch))),
  );
}

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter>
        <PluginsPage />
        <SudoPromptModal />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

function cardOf(code: string): HTMLElement {
  return screen.getByTestId(`plugin-card-${code}`);
}

describe('PluginsPage', () => {
  beforeEach(() => {
    resetV1Mock();
    resetLifecycleMock();
    setToken('mock-admin-token');
  });
  afterEach(() => {
    clearToken();
  });

  it('按真实市场接口展示版本、数据库支持和不兼容原因', async () => {
    mockPluginApi([
      plugin({
        code: 'flow', name: '流程审批', state: 'enabled', installed: true,
        version: '1.2.0', latest_version: '1.4.0', upgrade_available: true,
        description: '请假报销审批', provides: { menus: [{ title: '审批中心', url: '/plugin/flow' }] },
      }),
      plugin({ code: 'stats', name: '数据看板', description: '首页数据卡片' }),
      plugin({
        code: 'pg-only', name: '空间分析', databases: ['pgsql'],
        incompatible_reason: '当前数据库是 MySQL 8.4，这个插件只支持 PostgreSQL',
      }),
    ]);
    renderPage();

    expect(await screen.findByText('插件管理')).toBeInTheDocument();
    expect(await screen.findByText('流程审批')).toBeInTheDocument();
    expect(screen.getAllByText('PostgreSQL').length).toBeGreaterThan(0);
    expect(screen.getAllByText('MySQL').length).toBeGreaterThan(0);
    expect(within(cardOf('pg-only')).getByText('不支持当前数据库')).toBeInTheDocument();
    expect(within(cardOf('pg-only')).getByRole('button', { name: '安装并启用' })).toBeDisabled();
    expect(within(cardOf('stats')).getByRole('button', { name: '安装并启用' })).toBeEnabled();
    expect(within(cardOf('flow')).getByText('1.2.0 → 1.4.0')).toBeInTheDocument();
  });

  it('覆盖七种持久状态和异常诊断展示', async () => {
    mockPluginApi([
      plugin({ code: 'enabled-one', name: '已启用件', state: 'enabled', installed: true }),
      plugin({ code: 'disabled-one', name: '已停用件', state: 'disabled', installed: true }),
      plugin({ code: 'installing-one', name: '安装中件', state: 'installing', installed: true }),
      plugin({ code: 'upgrading-one', name: '升级中件', state: 'upgrading', installed: true }),
      plugin({ code: 'uninstalling-one', name: '卸载中件', state: 'uninstalling', installed: true }),
      plugin({ code: 'new-one', name: '未安装件', state: 'uninstalled' }),
      plugin({ code: 'broken-one', name: '异常件', state: 'broken', installed: true, derived_state: 'files_missing' }),
    ]);
    renderPage();

    await screen.findByText('已启用件');
    for (const text of ['已启用', '已停用', '安装中', '升级中', '卸载中', '未安装', '异常', '文件缺失']) {
      expect(screen.getAllByText(text).length).toBeGreaterThan(0);
    }
    expect(within(cardOf('broken-one')).getByText('插件文件缺失')).toBeInTheDocument();
  });

  it('安装请求真实提交并读取申请进度，完成后提示', async () => {
    mockPluginApi([plugin({ code: 'stats', name: '数据看板' })]);
    let installBody: unknown = null;
    server.use(
      http.post(`${v1}/plugins/stats/install`, async ({ request }) => {
        installBody = await request.json();
        return ok({ request_id: 'req-install', state: 'queued' });
      }),
    );
    mockLifecycle({ target_code: 'stats' });
    renderPage();

    await screen.findByText('数据看板');
    await userEvent.click(await within(cardOf('stats')).findByRole('button', { name: '安装并启用' }));

    await waitFor(() => expect(installBody).toEqual({}));
    expect(await screen.findByText(/已安装「数据看板」/)).toBeInTheDocument();
  });

  it('一键升级真实提交批量申请并显示汇总', async () => {
    mockPluginApi([
      plugin({
        code: 'flow', name: '流程审批', state: 'enabled', installed: true,
        version: '1.0.0', latest_version: '1.1.0', upgrade_available: true,
      }),
    ]);
    let batchBody: unknown = null;
    server.use(
      http.post(`${v1}/plugins/upgrade-all`, async ({ request }) => {
        batchBody = await request.json();
        return ok({ request_id: 'req-batch', state: 'queued' });
      }),
    );
    mockLifecycle({
      kind: 'plugin_upgrade_batch',
      target_code: '*',
      to_version: null,
      items: [{ code: 'flow', from_version: '1.0.0', to_version: '1.1.0', state: 'queued' }],
    });
    renderPage();

    await screen.findByText('流程审批');
    await userEvent.click(screen.getByRole('button', { name: '全部升级（1）' }));

    await waitFor(() => expect(batchBody).toEqual({}));
    expect(await screen.findByText(/已升级 1 个插件/)).toBeInTheDocument();
  });

  it('批量升级遇到二次验证时也走全局密码确认', async () => {
    mockPluginApi([
      plugin({
        code: 'flow', name: '流程审批', state: 'enabled', installed: true,
        version: '1.0.0', latest_version: '1.1.0', upgrade_available: true,
      }),
    ]);
    const password = crypto.randomUUID();
    let upgradeCalls = 0;
    server.use(
      http.post(`${v1}/plugins/upgrade-all`, () => {
        upgradeCalls += 1;
        if (upgradeCalls === 1) {
          return fail(403, 'SUDO_REQUIRED', '这项高危操作需要先完成二次验证');
        }
        return ok({ request_id: 'req-batch-sudo', state: 'queued' });
      }),
      http.post(`${v1}/sudo/confirm`, async ({ request }) => {
        expect(await request.json()).toEqual({ password });
        return ok({ sudo_until_time: '2026-12-21T00:10:00+08:00', expires_in: 600 });
      }),
    );
    mockLifecycle({
      request_id: 'req-batch-sudo',
      kind: 'plugin_upgrade_batch',
      target_code: '*',
      to_version: null,
      items: [{ code: 'flow', from_version: '1.0.0', to_version: '1.1.0', state: 'queued' }],
    });
    renderPage();

    await screen.findByText('流程审批');
    await userEvent.click(screen.getByRole('button', { name: '全部升级（1）' }));
    await userEvent.type(await screen.findByPlaceholderText('当前密码'), password);
    await userEvent.click(within(screen.getByRole('dialog', { name: '再确认一次身份' })).getByLabelText('confirm'));

    await waitFor(() => expect(upgradeCalls).toBe(2));
    expect(await screen.findByText(/已升级 1 个插件/)).toBeInTheDocument();
  });

  it('安装执行失败时展示失败原因和恢复引导', async () => {
    mockPluginApi([plugin({ code: 'stats', name: '数据看板' })]);
    server.use(
      http.post(`${v1}/plugins/stats/install`, () => ok({ request_id: 'req-failed', state: 'queued' })),
    );
    mockLifecycle({
      target_code: 'stats',
      state: 'failed',
      progress: 60,
      recovery_required: true,
      error_message: '迁移执行到一半连接断开',
    });
    renderPage();

    await screen.findByText('数据看板');
    await userEvent.click(await within(cardOf('stats')).findByRole('button', { name: '安装并启用' }));

    expect(await screen.findByText('没做完，也没能自动恢复，请马上联系负责部署的人')).toBeInTheDocument();
    expect(screen.getByText(/迁移执行到一半连接断开/)).toBeInTheDocument();
    expect(screen.getByText(/离线恢复流程/)).toBeInTheDocument();
  });

  it('停用遇到二次验证时输入当前密码并自动重试', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'enabled', installed: true }),
    ]);
    const password = `  ${crypto.randomUUID()}  `;
    let disableCalls = 0;
    let confirmBody: Record<string, unknown> | null = null;
    server.use(
      http.post(`${v1}/plugins/flow/disable`, () => {
        disableCalls += 1;
        if (disableCalls === 1) {
          return fail(403, 'SUDO_REQUIRED', '这项高危操作需要先完成二次验证');
        }
        return ok({
          request_id: 'req-disable', request_hash: HASH, plugin_code: 'flow', kind: 'disable',
          status: 'queued', stage_key: 'queued', actor_type: 'user', actor_ref: 'u-admin',
          attempt_no: 1, recovery_required: false, create_time: '2026-12-21T00:00:00+08:00',
          update_time: '2026-12-21T00:00:00+08:00',
        });
      }),
      http.post(`${v1}/sudo/confirm`, async ({ request }) => {
        confirmBody = await request.json() as Record<string, unknown>;
        return ok({ sudo_until_time: '2026-12-21T00:10:00+08:00', expires_in: 600 });
      }),
    );
    mockLifecycle({ kind: 'plugin_disable', target_code: 'flow' });
    renderPage();

    await screen.findByText('流程审批');
    await userEvent.click(await within(cardOf('flow')).findByRole('button', { name: '停用' }));
    const passwordInput = await screen.findByPlaceholderText('当前密码');
    await userEvent.type(passwordInput, password);
    await userEvent.click(within(screen.getByRole('dialog', { name: '再确认一次身份' })).getByLabelText('confirm'));

    await waitFor(() => expect(disableCalls).toBe(2));
    expect(confirmBody).toEqual({ password });
    expect(await screen.findByText(/已停用「流程审批」/)).toBeInTheDocument();
  });

  it('二次验证密码输错时留在弹窗，改对后继续原操作', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'enabled', installed: true }),
    ]);
    const wrongPassword = crypto.randomUUID();
    const password = crypto.randomUUID();
    const router = {
      state: { location: { pathname: '/system/plugins', search: '' } },
      navigate: vi.fn(),
    };
    const unbind = bindGlobalEvents(router, new QueryClient());
    let disableCalls = 0;
    let confirmCalls = 0;
    server.use(
      http.post(`${v1}/plugins/flow/disable`, () => {
        disableCalls += 1;
        if (disableCalls === 1) {
          return fail(403, 'SUDO_REQUIRED', '这项高危操作需要先完成二次验证');
        }
        return ok({ request_id: 'req-disable', state: 'queued' });
      }),
      http.post(`${v1}/sudo/confirm`, async ({ request }) => {
        confirmCalls += 1;
        const body = await request.json() as Record<string, unknown>;
        if (confirmCalls === 1) {
          expect(body).toEqual({ password: wrongPassword });
          return fail(401, 'CREDENTIAL_INVALID', '密码不对，请重新输入');
        }
        expect(body).toEqual({ password });
        return ok({ sudo_until_time: '2026-12-21T00:10:00+08:00', expires_in: 600 });
      }),
    );
    mockLifecycle({ kind: 'plugin_disable', target_code: 'flow' });
    renderPage();

    await screen.findByText('流程审批');
    await userEvent.click(await within(cardOf('flow')).findByRole('button', { name: '停用' }));
    const passwordInput = await screen.findByPlaceholderText('当前密码');
    await userEvent.type(passwordInput, wrongPassword);
    await userEvent.click(within(screen.getByRole('dialog', { name: '再确认一次身份' })).getByLabelText('confirm'));

    expect(await screen.findByText('密码不对，请重新输入')).toBeInTheDocument();
    expect(router.navigate).not.toHaveBeenCalled();
    expect(screen.getByRole('dialog', { name: '再确认一次身份' })).toBeInTheDocument();
    expect(disableCalls).toBe(1);

    await userEvent.clear(passwordInput);
    await userEvent.type(passwordInput, password);
    await userEvent.click(within(screen.getByRole('dialog', { name: '再确认一次身份' })).getByLabelText('confirm'));

    await waitFor(() => expect(disableCalls).toBe(2));
    expect(confirmCalls).toBe(2);
    expect(await screen.findByText(/已停用「流程审批」/)).toBeInTheDocument();
    expect(router.navigate).not.toHaveBeenCalled();
    unbind();
  });

  it('卸载确认明确保留业务数据且没有删表选项，提交 purge_data=false', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'installed', installed: true }),
    ]);
    server.use(
      http.get(`${v1}/plugins/runtime`, () => fail(404, 'NOT_FOUND', '接口不存在')),
    );
    let uninstallBody: Record<string, unknown> | null = null;
    server.use(
      http.post(`${v1}/plugins/flow/uninstall`, async ({ request }) => {
        uninstallBody = await request.json() as Record<string, unknown>;
        return ok({ request_id: 'req-uninstall', state: 'queued' });
      }),
    );
    mockLifecycle({ kind: 'plugin_disable', target_code: 'flow' });
    renderPage();

    await userEvent.click(await screen.findByText('流程审批'));
    await userEvent.click(await screen.findByRole('button', { name: '卸载' }));

    expect(await screen.findByText('业务数据表永远保留，1.0 不提供网页删表清理；重新安装后可以继续使用原有数据。', { exact: false })).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: /同时删除/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /删除数据/ })).not.toBeInTheDocument();
    expect(screen.queryByRole('checkbox')).not.toBeInTheDocument();

    await userEvent.click(within(screen.getByRole('dialog', { name: '卸载「流程审批」？' })).getByLabelText('confirm'));
    await waitFor(() => expect(uninstallBody).toEqual({ purge_data: false }));
    expect(await screen.findByText(/业务数据已保留/)).toBeInTheDocument();
  });

  it('卸载遇到二次验证时按挑战换一次性 token 重试并携带 X-Sudo-Token', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'installed', installed: true }),
    ]);
    server.use(
      http.get(`${v1}/plugins/runtime`, () => fail(404, 'NOT_FOUND', '接口不存在')),
    );
    const password = crypto.randomUUID();
    const sequence: string[] = [];
    let challengeBody: Record<string, unknown> | null = null;
    let verifyBody: Record<string, unknown> | null = null;
    const sudoTokens: (string | null)[] = [];
    server.use(
      http.post(`${v1}/plugins/flow/uninstall`, ({ request }) => {
        sudoTokens.push(request.headers.get('x-sudo-token'));
        sequence.push('uninstall');
        if (sudoTokens.length === 1) {
          return fail(403, 'SUDO_REQUIRED', '这项高危操作需要先完成二次验证');
        }
        return ok({ request_id: 'req-uninstall-sudo', state: 'queued' });
      }),
      http.post(`${v1}/security/sudo/challenges`, async ({ request }) => {
        sequence.push('challenge');
        challengeBody = await request.json() as Record<string, unknown>;
        return ok({
          challenge_id: 'challenge-1',
          methods: ['password'],
          expires_at: '2026-12-21T00:05:00+08:00',
        });
      }),
      http.post(`${v1}/security/sudo/verify`, async ({ request }) => {
        sequence.push('verify');
        verifyBody = await request.json() as Record<string, unknown>;
        return ok({
          approval_id: 'approval-1',
          sudo_token: 'one-shot-token-1',
          expires_at: '2026-12-21T00:05:00+08:00',
        });
      }),
      // 旧窗口接口不应再被卸载流程调用；真被调就暴露为未命中断言。
      http.post(`${v1}/sudo/confirm`, () => {
        sequence.push('confirm');
        return ok({ sudo_until_time: '2026-12-21T00:10:00+08:00', expires_in: 600 });
      }),
    );
    mockLifecycle({ kind: 'plugin_uninstall', target_code: 'flow' });
    renderPage();

    await userEvent.click(await screen.findByText('流程审批'));
    await userEvent.click(await screen.findByRole('button', { name: '卸载' }));
    await userEvent.click(within(screen.getByRole('dialog', { name: '卸载「流程审批」？' })).getByLabelText('confirm'));

    const input = await screen.findByPlaceholderText('当前密码');
    await userEvent.type(input, password);
    // 卸载确认弹窗关闭动画期间新旧两个 semi-modal 共享 semi-modal-title id，
    // 对话框 accessible name 会算错；直接按密码输入框所属的 dialog 圈定确认按钮。
    const sudoDialog = input.closest('[role="dialog"]') as HTMLElement;
    await userEvent.click(within(sudoDialog).getByLabelText('confirm'));

    await waitFor(() => expect(sequence).toEqual(['uninstall', 'challenge', 'verify', 'uninstall']));
    expect(challengeBody).toEqual({
      operation: 'plugin_uninstall',
      plugin_code: 'flow',
      target_version: null,
      package_sha256: null,
      request_hash: '605168c22a082251adb8b496f5af9b2bfb6916d5ace68f8663be98884978e9f2',
    });
    expect(verifyBody).toEqual({ challenge_id: 'challenge-1', method: 'password', credential: password });
    expect(sudoTokens).toEqual([null, 'one-shot-token-1']);
    expect(await screen.findByText(/业务数据已保留/)).toBeInTheDocument();
  });

  it('卸载二次验证密码输错时留在弹窗，改对后换新挑战继续', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'installed', installed: true }),
    ]);
    server.use(
      http.get(`${v1}/plugins/runtime`, () => fail(404, 'NOT_FOUND', '接口不存在')),
    );
    const wrongPassword = crypto.randomUUID();
    const password = crypto.randomUUID();
    let uninstallCalls = 0;
    let verifyCalls = 0;
    server.use(
      http.post(`${v1}/plugins/flow/uninstall`, () => {
        uninstallCalls += 1;
        if (uninstallCalls === 1) {
          return fail(403, 'SUDO_REQUIRED', '这项高危操作需要先完成二次验证');
        }
        return ok({ request_id: 'req-uninstall-sudo', state: 'queued' });
      }),
      http.post(`${v1}/security/sudo/challenges`, () =>
        ok({
          challenge_id: `challenge-${crypto.randomUUID()}`,
          methods: ['password'],
          expires_at: '2026-12-21T00:05:00+08:00',
        }),
      ),
      http.post(`${v1}/security/sudo/verify`, async ({ request }) => {
        verifyCalls += 1;
        const body = await request.json() as { credential?: string };
        if (body.credential !== password) {
          return fail(401, 'CREDENTIAL_INVALID', '密码不对，请重新输入');
        }
        return ok({
          approval_id: 'approval-1',
          sudo_token: 'one-shot-token-2',
          expires_at: '2026-12-21T00:05:00+08:00',
        });
      }),
    );
    mockLifecycle({ kind: 'plugin_uninstall', target_code: 'flow' });
    renderPage();

    await userEvent.click(await screen.findByText('流程审批'));
    await userEvent.click(await screen.findByRole('button', { name: '卸载' }));
    await userEvent.click(within(screen.getByRole('dialog', { name: '卸载「流程审批」？' })).getByLabelText('confirm'));

    const passwordInput = await screen.findByPlaceholderText('当前密码');
    await userEvent.type(passwordInput, wrongPassword);
    const sudoDialog = passwordInput.closest('[role="dialog"]') as HTMLElement;
    await userEvent.click(within(sudoDialog).getByLabelText('confirm'));

    expect(await screen.findByText('密码不对，请重新输入')).toBeInTheDocument();
    expect(screen.getByPlaceholderText('当前密码')).toBeInTheDocument();
    expect(uninstallCalls).toBe(1);

    await userEvent.clear(passwordInput);
    await userEvent.type(passwordInput, password);
    await userEvent.click(within(sudoDialog).getByLabelText('confirm'));

    await waitFor(() => expect(uninstallCalls).toBe(2));
    expect(verifyCalls).toBe(2);
    expect(await screen.findByText(/业务数据已保留/)).toBeInTheDocument();
  });

  it('正式部署版本关闭安装升级卸载入口并保留诊断说明', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'enabled', installed: true, derived_state: 'assembly_mismatch' }),
      plugin({ code: 'stats', name: '数据看板' }),
    ], { compiled: true });
    renderPage();

    expect(await screen.findByText(/正式部署版本/)).toBeInTheDocument();
    await screen.findByText('数据看板');
    expect(screen.queryByRole('button', { name: '安装并启用' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '上传安装包' })).not.toBeInTheDocument();
    expect(within(cardOf('flow')).getByText('插件装配异常')).toBeInTheDocument();
    expect(within(cardOf('flow')).getByRole('button', { name: '停用' })).toBeEnabled();
  });

  it('别的会话还有操作时会继续刷新列表，不一直锁住页面', async () => {
    const item = plugin({ code: 'flow', name: '流程审批', state: 'enabled', installed: true, task_state: 'running' });
    let marketRequests = 0;
    mockPluginApi([item]);
    server.use(
      http.get(`${v1}/plugins/market`, () => {
        marketRequests += 1;
        return ok({ items: [item] });
      }),
    );
    renderPage();

    await screen.findByText('流程审批');
    const firstCount = marketRequests;

    await waitFor(() => expect(marketRequests).toBeGreaterThan(firstCount), { timeout: 4000 });
  });

  it('运行清单接口未就绪时不吞错，启停入口禁用并给出说明', async () => {
    mockPluginApi([
      plugin({ code: 'flow', name: '流程审批', state: 'enabled', installed: true }),
    ]);
    server.use(
      http.get(`${v1}/plugins/runtime`, () => fail(404, 'NOT_FOUND', '接口不存在')),
    );
    renderPage();

    expect(await screen.findByText(/插件运行清单接口还没有就绪/)).toBeInTheDocument();
    await screen.findByText('流程审批');
    expect(within(cardOf('flow')).getByRole('button', { name: '停用' })).toBeDisabled();
  });
});
