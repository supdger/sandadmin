import { afterEach, describe, expect, it, vi } from 'vitest';

import { clearToken, setToken } from '@/lib/authToken';
import {
  canonicalJson,
  uploadPluginPackage,
  normalizePluginOperation,
  type PluginMarketItem,
  type PluginsOverview,
} from '@/api/v1/plugins';
import { compatibilityOf, isRequestRunning } from './pluginView';

const HASH = 'b'.repeat(64);

function marketItem(patch: Partial<PluginMarketItem>): PluginMarketItem {
  return {
    id: 'plugin-x',
    code: 'x',
    name: '测试插件',
    version: '1.0.0',
    state: 'uninstalled',
    task_state: null,
    rolled_back: false,
    signature_verified: true,
    description: null,
    provides: null,
    install_time: null,
    latest_version: '1.0.0',
    installed: false,
    upgrade_available: false,
    ...patch,
  };
}

afterEach(() => {
  vi.unstubAllGlobals();
  clearToken();
});

describe('plugins API contract helpers', () => {
  it('canonicalJson 对对象键排序，同一请求体得到稳定摘要输入', () => {
    expect(canonicalJson({ b: 1, a: { d: true, c: 'x' } })).toBe('{"a":{"c":"x","d":true},"b":1}');
  });


  it('uploadPluginPackage 把插件编码放进 multipart 请求并带 sudo 头', async () => {
    setToken('mock-admin-token');
    let seen: Record<string, unknown> = {};
    vi.stubGlobal('fetch', vi.fn(async (_url: string | URL | Request, init?: RequestInit) => {
      const form = init?.body as FormData;
      const headers = new Headers(init?.headers);
      seen = {
        mode: form.get('mode'),
        plugin_code: form.get('plugin_code'),
        has_file: form.get('package') instanceof File,
        sudo: headers.get('x-sudo-token'),
      };
      return new Response(JSON.stringify({
        code: 'OK',
        message: '操作成功',
        data: { request_id: 'req-upload' },
        request_id: 'test',
      }), { status: 200, headers: { 'Content-Type': 'application/json' } });
    }));

    const accepted = await uploadPluginPackage(
      new File(['zip-bytes'], 'sand-ai.zip'),
      'install',
      'sand-ai',
      { sudoToken: 'sudo-upload' },
    );

    expect(accepted.request_id).toBe('req-upload');
    expect(seen).toEqual({
      mode: 'install',
      plugin_code: 'sand-ai',
      has_file: true,
      sudo: 'sudo-upload',
    });
  });

  it('normalizePluginOperation 识别 N00 LifecycleRequestRecord', () => {
    const operation = normalizePluginOperation({
      request_id: 'req-1',
      request_hash: HASH,
      plugin_code: 'sand-ai',
      target_version: '1.2.0',
      kind: 'enable',
      status: 'recovering',
      stage_key: 'verify',
      actor_type: 'user',
      actor_ref: 'u-1',
      attempt_no: 1,
      recovery_required: true,
      last_error_code: 'PLUGIN_FILES_MISSING',
      create_time: '2026-12-21T00:00:00+08:00',
      update_time: '2026-12-21T00:00:01+08:00',
    });

    expect(operation).toMatchObject({
      id: 'req-1',
      kind: 'enable',
      plugin_code: 'sand-ai',
      status: 'recovering',
      stage_key: 'verify',
      recovery_required: true,
      error_code: 'PLUGIN_FILES_MISSING',
    });
    expect(isRequestRunning(operation.status)).toBe(true);
  });

  it('normalizePluginOperation 兼容当前运行接口的旧字段', () => {
    const operation = normalizePluginOperation({
      id: 'req-old',
      kind: 'plugin_uninstall',
      target_code: 'flow',
      to_version: null,
      state: 'failed',
      stage: '正在卸载',
      progress: 70,
      rolled_back: true,
      error_code: 'PLUGIN_BUSY',
      error_message: '已有别的安装或升级在进行',
      items: null,
    });

    expect(operation).toMatchObject({
      id: 'req-old',
      kind: 'uninstall',
      status: 'failed',
      rolled_back: true,
      error_code: 'PLUGIN_BUSY',
    });
  });

  it('compatibilityOf 按宿主 MySQL 拦截 PostgreSQL 专属插件', () => {
    const overview: PluginsOverview = {
      compiled: false,
      package_ops_enabled: true,
      signature_required: true,
      database_driver: 'mysql',
      database_version: '8.4',
    };
    const result = compatibilityOf(
      marketItem({ databases: ['pgsql'], incompatible_reason: '只支持 PostgreSQL' }),
      overview,
    );

    expect(result.status).toBe('incompatible');
    expect(result.reason).toBe('只支持 PostgreSQL');
  });

  it('compatibilityOf 不猜缺失的兼容信息', () => {
    const result = compatibilityOf(marketItem({}), undefined);
    expect(result.status).toBe('unknown');
  });
});
