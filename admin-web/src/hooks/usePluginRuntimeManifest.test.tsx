import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, renderHook, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import { adminGet, resetAuthzVersion } from '@/lib/adminClient';
import { server } from '@/mocks/server';
import {
  resetPluginRuntimeAssemblyBaseline,
  usePluginRuntimeManifest,
} from './usePluginRuntimeManifest';

const runtimeUrl = `${env.apiBaseUrl}/admin/v1/plugins/runtime`;
const sha = (letter: string) => letter.repeat(64);

function manifest(release: string, letter = 'a') {
  return {
    assembly_release_id: release,
    assembly_sha256: sha(letter),
    state_version: 1,
    authz_version: 1,
    generated_time: '2026-12-21T00:00:00Z',
    plugins: [
      {
        app: 'sand-hello',
        version: '1.0.0',
        state: 'enabled',
        derived_state: 'ready',
        state_version: 1,
        route_prefix: '/api/admin/v1/plugin/sand-hello/',
        frontend_route_prefix: '/plugin/sand-hello/',
        frontend_entry: 'sand-hello',
        menu_keys: ['plugin:sand-hello'],
        extension_slots: ['sand_hello.workbench_card'],
        active_release_id: release,
      },
    ],
  };
}

function mockRuntime(body: unknown = manifest('release-a')) {
  server.use(http.get(runtimeUrl, () => HttpResponse.json({ code: 'OK', data: body, request_id: 't' })));
}

function wrapper({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

describe('usePluginRuntimeManifest', () => {
  afterEach(() => {
    resetPluginRuntimeAssemblyBaseline();
    resetAuthzVersion();
  });

  it('拉取运行期清单并只暴露启用且装配一致的插件', async () => {
    mockRuntime();
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(result.current.data?.assembly_release_id).toBe('release-a');
    expect(result.current.enabledPlugins.map((plugin) => plugin.app)).toEqual(['sand-hello']);
    expect(result.current.versionMismatch).toBe(false);
  });

  it('接受契约中可省略的前端入口与激活代次字段', async () => {
    const body = manifest('release-a');
    Reflect.deleteProperty(body.plugins[0], 'frontend_entry');
    Reflect.deleteProperty(body.plugins[0], 'active_release_id');
    mockRuntime(body);
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(result.current.enabledPlugins.map((plugin) => plugin.app)).toEqual(['sand-hello']);
  });

  it('插件激活代次与当前装配不一致时不暴露该插件', async () => {
    const body = manifest('release-a');
    body.plugins[0].active_release_id = 'release-old';
    mockRuntime(body);
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(result.current.enabledPlugins).toEqual([]);
  });

  it('refresh 会让运行期清单缓存失效并重新拉取', async () => {
    let requests = 0;
    server.use(
      http.get(runtimeUrl, () => {
        requests += 1;
        return HttpResponse.json({ code: 'OK', data: manifest('release-a'), request_id: 't' });
      }),
    );
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(requests).toBe(1);
    act(() => result.current.refresh());

    await waitFor(() => expect(requests).toBe(2));
  });

  it('权限版本变化时立即失效并重新拉取运行期清单', async () => {
    let authzVersion = '1';
    let runtimeRequests = 0;
    const probeUrl = `${env.apiBaseUrl}/admin/v1/authz-probe`;
    server.use(
      http.get(runtimeUrl, () => {
        runtimeRequests += 1;
        return HttpResponse.json({ code: 'OK', data: manifest('release-a'), request_id: 't' });
      }),
      http.get(probeUrl, () =>
        HttpResponse.json(
          { code: 'OK', data: null, request_id: 'probe' },
          { headers: { 'x-authz-version': authzVersion } },
        ),
      ),
    );
    await adminGet('/authz-probe');
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    expect(runtimeRequests).toBe(1);
    authzVersion = '2';
    await act(async () => {
      await adminGet('/authz-probe');
    });

    await waitFor(() => expect(runtimeRequests).toBe(2));
  });

  it('装配代次变化时标记版本不匹配而不是崩溃', async () => {
    let release = 'release-a';
    let letter = 'a';
    server.use(
      http.get(runtimeUrl, () =>
        HttpResponse.json({ code: 'OK', data: manifest(release, letter), request_id: 't' }),
      ),
    );
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isSuccess).toBe(true));
    release = 'release-b';
    letter = 'b';
    act(() => result.current.refresh());

    await waitFor(() => expect(result.current.versionMismatch).toBe(true));
    expect(result.current.data?.assembly_release_id).toBe('release-b');
  });

  it('后端返回 ASSEMBLY_MISMATCH 时按版本不匹配降级', async () => {
    server.use(
      http.get(runtimeUrl, () =>
        HttpResponse.json(
          { code: 'ASSEMBLY_MISMATCH', message: '后台功能已更新，请刷新页面', request_id: 't' },
          { status: 409 },
        ),
      ),
    );
    const { result } = renderHook(() => usePluginRuntimeManifest({ refetchInterval: false }), { wrapper });

    await waitFor(() => expect(result.current.isError).toBe(true));
    expect(result.current.versionMismatch).toBe(true);
  });
});
