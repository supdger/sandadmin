import type { Page } from '@playwright/test';

import { isRealAcceptance } from './env';
import { sha256Hex } from './contracts';

export interface RuntimePluginSeed {
  app: string;
  name?: string;
  version?: string;
  state?: 'disabled' | 'enabled' | 'broken' | 'uninstalled';
  derived_state?: 'ready' | 'draining' | 'blocked' | 'files_missing' | 'assembly_mismatch' | 'recovery_required';
  incompatibleDatabase?: boolean;
  missingDependency?: boolean;
  missingFiles?: boolean;
}

export interface RuntimeMockOptions {
  plugins: RuntimePluginSeed[];
  password?: string;
  includeCoreMenus?: boolean;
}

function runtimeHash(input: string): string {
  return sha256Hex(`sandadmin-acceptance:${input}`);
}

/** 给 dev+MSW 环境补 N00 目标端点；真实验收环境必须直接打真实后端，不用 mock。 */
export async function installN00RuntimeMock(page: Page, options: RuntimeMockOptions): Promise<void> {
  if (isRealAcceptance) {
    return;
  }
  const serializable = {
    ...options,
    plugins: options.plugins.map((plugin) => ({
      ...plugin,
      assembly_sha256: runtimeHash(`assembly:${plugin.app}`),
      request_hash: runtimeHash(`request:${plugin.app}`),
    })),
  };
  await page.evaluate(async (rawOptions) => {
    // @ts-expect-error Vite 只在浏览器运行时解析这个绝对开发路径
    const browserModule = await import('/src/mocks/browser.ts');
    // @ts-expect-error Vite 只在浏览器运行时解析这个依赖预构建路径
    const msw = await import('/node_modules/.vite/deps/msw.js');
    type ResolverContext = { request: Request; params: Record<string, string | string[]> };
    type Resolver = (context: ResolverContext) => unknown;
    type HttpMethod = (path: string, resolver: Resolver) => unknown;
    const http = msw.http as unknown as Record<'get' | 'post', HttpMethod>;
    const response = msw.HttpResponse as unknown as {
      json: (body: unknown, init?: { status?: number; headers?: Record<string, string> }) => unknown;
    };

    const now = () => new Date().toISOString();
    const envelope = (data: unknown, status = 200) =>
      response.json({ code: 'OK', message: '操作成功', data, request_id: `n00-${Math.random().toString(36).slice(2, 10)}` }, { status });
    const failure = (status: number, code: string, message: string, fields?: Record<string, string[]>) =>
      response.json({ code, message, ...(fields ? { fields } : {}), request_id: `n00-${Math.random().toString(36).slice(2, 10)}` }, { status });

    interface PluginState {
      app: string;
      name: string;
      version: string;
      state: 'installing' | 'disabled' | 'enabled' | 'upgrading' | 'uninstalling' | 'uninstalled' | 'broken';
      derived_state: 'ready' | 'draining' | 'blocked' | 'files_missing' | 'assembly_mismatch' | 'recovery_required';
      assembly_sha256: string;
      request_hash: string;
      incompatibleDatabase: boolean;
      missingDependency: boolean;
      missingFiles: boolean;
    }

    const plugins: PluginState[] = rawOptions.plugins.map((plugin) => ({
      app: plugin.app,
      name: plugin.name ?? plugin.app,
      version: plugin.version ?? '1.0.0',
      state: plugin.state ?? 'disabled',
      derived_state: plugin.derived_state ?? 'ready',
      assembly_sha256: plugin.assembly_sha256,
      request_hash: plugin.request_hash,
      incompatibleDatabase: plugin.incompatibleDatabase === true,
      missingDependency: plugin.missingDependency === true,
      missingFiles: plugin.missingFiles === true,
    }));
    let stateVersion = 7;
    let authzVersion = 3;
    let requestSeq = 1;
    let challengeSeq = 1;
    const consumedTokens = new Set<string>();
    const liveTokens = new Map<string, Record<string, unknown>>();
    const challenges = new Map<string, Record<string, unknown>>();
    const requests = new Map<string, Record<string, unknown> & { polls: number; action: string; app: string }>();

    const pluginItem = (plugin: PluginState) => ({
      app: plugin.app,
      version: plugin.version,
      state: plugin.state,
      derived_state: plugin.derived_state,
      state_version: stateVersion,
      route_prefix: `/api/admin/v1/plugin/${plugin.app}/`,
      frontend_route_prefix: `/plugin/${plugin.app}/`,
      frontend_entry: `${plugin.app}/index`,
      menu_keys: [`plugin:${plugin.app}`],
      extension_slots: [`sand_${plugin.app.replaceAll('-', '_')}.workbench`],
      active_release_id: `release-${plugin.app}-1`,
    });

    const manifest = () => ({
      assembly_release_id: 'assembly-acceptance-1',
      assembly_sha256: plugins[0]?.assembly_sha256 ?? '0'.repeat(64),
      state_version: stateVersion,
      authz_version: authzVersion,
      generated_time: now(),
      plugins: plugins.filter((plugin) => plugin.state === 'enabled').map(pluginItem),
    });

    const lifecyclePublic = (request: Record<string, unknown>) => ({ ...request, polls: undefined, action: undefined });

    const finishRequest = (request: Record<string, unknown> & { polls: number; action: string; app: string }) => {
      const plugin = plugins.find((item) => item.app === request.app);
      if (!plugin) return;
      if (request.action === 'enable') {
        plugin.state = 'enabled';
        plugin.derived_state = plugin.missingFiles ? 'files_missing' : 'ready';
      }
      if (request.action === 'disable') {
        plugin.state = 'disabled';
        plugin.derived_state = 'draining';
      }
      if (request.action === 'uninstall') {
        plugin.state = 'uninstalled';
        plugin.derived_state = 'ready';
      }
      if (request.action === 'install') {
        plugin.state = 'disabled';
        plugin.derived_state = 'ready';
      }
      stateVersion += 1;
      authzVersion += 1;
    };

    const createLifecycle = (action: string, plugin: PluginState, requestHash: string) => {
      const id = `n00-request-${requestSeq}`;
      requestSeq += 1;
      const record = {
        request_id: id,
        request_hash: requestHash,
        plugin_code: plugin.app,
        target_version: plugin.version,
        kind: action,
        status: 'queued',
        stage_key: 'check',
        actor_type: 'user',
        actor_ref: 'u-admin',
        fence_token: null,
        attempt_no: 1,
        release_id: null,
        previous_release_id: null,
        migration_batch_id: null,
        recovery_ref: null,
        approval_id: null,
        recovery_required: false,
        last_error_code: null,
        create_time: now(),
        update_time: now(),
        polls: 0,
        action,
        app: plugin.app,
      };
      requests.set(id, record);
      return record;
    };

    const sudoTokenFor = (request: Request) => request.headers.get('x-sudo-token') ?? '';
    const requireSudo = (request: Request) => {
      const token = sudoTokenFor(request);
      if (!token || !liveTokens.has(token)) {
        return failure(403, 'SUDO_REQUIRED', '这个操作需要先完成二次验证');
      }
      if (consumedTokens.has(token)) {
        return failure(403, 'SUDO_CHALLENGE_CONSUMED', '二次验证凭据已经用过，请重新验证');
      }
      return null;
    };
    const consumeSudo = (request: Request) => {
      const token = sudoTokenFor(request);
      consumedTokens.add(token);
    };

    const menuItems = () => {
      const core = rawOptions.includeCoreMenus === false
        ? []
        : [
            { key: 'workbench', type: 'page', title: '工作台', icon: 'home', path: '/', url: null },
            {
              key: 'system-settings',
              type: 'group',
              title: '系统设置',
              icon: 'setting',
              path: null,
              url: null,
              children: [
                { key: 'preferences', type: 'page', title: '偏好设置', icon: 'setting', path: '/preferences', url: null },
                { key: 'system:plugin', type: 'page', title: '插件管理', icon: 'layers', path: '/system/plugins', url: null },
                { key: 'system:task', type: 'page', title: '任务中心', icon: 'clock', path: '/system/tasks', url: null },
              ],
            },
          ];
      const pluginMenus = plugins
        .filter((plugin) => plugin.state === 'enabled')
        .map((plugin) => ({
          key: `plugin:${plugin.app}`,
          type: 'page',
          title: plugin.name,
          icon: 'star',
          path: `/plugin/${plugin.app}`,
          url: null,
          plugin: plugin.app,
        }));
      return [...core, ...pluginMenus];
    };

    browserModule.worker.use(
      http.get('/api/admin/v1/plugins/runtime', () => envelope(manifest())),
      http.get('/api/admin/v1/me/menus', () => envelope({ menu_version: stateVersion, items: menuItems() })),
      http.post('/api/admin/v1/security/sudo/challenges', async ({ request }) => {
        const body = (await request.json()) as Record<string, unknown>;
        const id = `sudo-challenge-${challengeSeq}`;
        challengeSeq += 1;
        const challenge = {
          challenge_id: id,
          methods: ['password'],
          expires_at: new Date(Date.now() + 300_000).toISOString(),
          operation: body.operation,
          plugin_code: body.plugin_code,
          request_hash: body.request_hash,
        };
        challenges.set(id, challenge);
        return envelope({
          challenge_id: id,
          methods: ['password'],
          expires_at: challenge.expires_at,
        });
      }),
      http.post('/api/admin/v1/security/sudo/verify', async ({ request }) => {
        const body = (await request.json()) as { challenge_id?: string; method?: string; credential?: string };
        const challenge = body.challenge_id ? challenges.get(body.challenge_id) : undefined;
        if (!challenge) {
          return failure(403, 'SUDO_CHALLENGE_INVALID', '二次验证挑战不存在或已经过期');
        }
        if (body.credential !== (rawOptions.password ?? 'Admin@123456')) {
          return failure(403, 'CREDENTIAL_INVALID', '密码不正确，请重新输入');
        }
        challenges.delete(String(body.challenge_id));
        const token = `sudo-token-${challengeSeq}-${Math.random().toString(36).slice(2, 8)}`;
        challengeSeq += 1;
        const approval = {
          approval_id: `approval-${challengeSeq}`,
          sudo_token: token,
          user_id: 'u-admin',
          session_id: 'session-acceptance',
          authz_version: authzVersion,
          operation: challenge.operation,
          plugin_code: challenge.plugin_code,
          target_version: null,
          package_sha256: null,
          request_hash: challenge.request_hash,
          expires_at: new Date(Date.now() + 300_000).toISOString(),
          consumed_at: null,
        };
        liveTokens.set(token, approval);
        return envelope(approval);
      }),
      http.post('/api/admin/v1/plugins/:pluginCode/enable', async ({ request, params }) => {
        const plugin = plugins.find((item) => item.app === String(params.pluginCode));
        if (!plugin || plugin.state === 'uninstalled') return failure(404, 'PLUGIN_NOT_FOUND', '没有找到这个插件');
        const body = (await request.json()) as { expected_state_version?: number };
        if (body.expected_state_version !== undefined && body.expected_state_version !== stateVersion) {
          return failure(409, 'STALE_VERSION', '插件状态刚变过，请刷新后再试');
        }
        if (plugin.state === 'enabled') return failure(409, 'PLUGIN_ALREADY_ENABLED', '这个插件已经启用');
        if (plugin.state === 'broken') return failure(409, 'PLUGIN_RECOVERY_REQUIRED', '插件处于异常状态，请先按恢复引导处理');
        if (plugin.incompatibleDatabase) return failure(422, 'PLUGIN_DB_INCOMPATIBLE', '这个插件不支持当前数据库版本');
        if (plugin.missingDependency) return failure(422, 'PLUGIN_DEPENDENCY_MISSING', '这个插件依赖的前置插件还没有启用');
        if (plugin.missingFiles) return failure(422, 'PLUGIN_FILES_MISSING', '插件文件缺失，请先恢复文件');
        const sudoFailure = requireSudo(request);
        if (sudoFailure) return sudoFailure;
        consumeSudo(request);
        return envelope(lifecyclePublic(createLifecycle('enable', plugin, plugin.request_hash)));
      }),
      http.post('/api/admin/v1/plugins/:pluginCode/disable', async ({ request, params }) => {
        const plugin = plugins.find((item) => item.app === String(params.pluginCode));
        if (!plugin || plugin.state === 'uninstalled') return failure(404, 'PLUGIN_NOT_FOUND', '没有找到这个插件');
        if (plugin.state === 'disabled') return failure(409, 'PLUGIN_ALREADY_DISABLED', '这个插件已经停用');
        const sudoFailure = requireSudo(request);
        if (sudoFailure) return sudoFailure;
        consumeSudo(request);
        return envelope(lifecyclePublic(createLifecycle('disable', plugin, plugin.request_hash)));
      }),
      http.post('/api/admin/v1/plugins/:pluginCode/uninstall', async ({ request, params }) => {
        const plugin = plugins.find((item) => item.app === String(params.pluginCode));
        if (!plugin) return failure(404, 'PLUGIN_NOT_FOUND', '没有找到这个插件');
        const body = (await request.json().catch(() => ({}))) as { purge_data?: boolean };
        if (body.purge_data === true) {
          return failure(422, 'PLUGIN_PURGE_FORBIDDEN', '网页卸载会保留业务数据；如需清理，请联系部署人员走离线维护流程');
        }
        if (plugin.state !== 'disabled') {
          return failure(409, 'PLUGIN_STATE_TRANSITION_INVALID', '请先停用插件，再卸载');
        }
        const sudoFailure = requireSudo(request);
        if (sudoFailure) return sudoFailure;
        consumeSudo(request);
        return envelope(lifecyclePublic(createLifecycle('uninstall', plugin, plugin.request_hash)));
      }),
      http.post('/api/admin/v1/plugins/:pluginCode/install', async ({ request, params }) => {
        const plugin = plugins.find((item) => item.app === String(params.pluginCode));
        if (!plugin) return failure(404, 'PLUGIN_NOT_FOUND', '没有找到这个插件');
        if (plugin.state !== 'uninstalled') return failure(409, 'PLUGIN_ALREADY_INSTALLED', '这个插件已经安装');
        if (plugin.incompatibleDatabase) return failure(422, 'PLUGIN_DB_INCOMPATIBLE', '这个插件不支持当前数据库版本');
        if (plugin.missingDependency) return failure(422, 'PLUGIN_DEPENDENCY_MISSING', '这个插件依赖的前置插件还没有安装');
        const sudoFailure = requireSudo(request);
        if (sudoFailure) return sudoFailure;
        consumeSudo(request);
        return envelope(lifecyclePublic(createLifecycle('install', plugin, plugin.request_hash)));
      }),
      http.get('/api/admin/v1/lifecycle-requests/:requestId', ({ params }) => {
        const request = requests.get(String(params.requestId));
        if (!request) {
          return failure(404, 'LIFECYCLE_REQUEST_NOT_FOUND', '没有找到这条生命周期申请');
        }
        if (request.status === 'queued' || request.status === 'running') {
          request.polls += 1;
          request.status = request.polls >= 2 ? 'succeeded' : 'running';
          request.stage_key = request.polls >= 2 ? 'verify' : 'check';
          request.update_time = now();
          if (request.status === 'succeeded') {
            finishRequest(request);
          }
        }
        return envelope(lifecyclePublic(request));
      }),
    );
  }, serializable);
}
