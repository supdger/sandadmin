import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import { createMemoryRouter, RouterProvider } from 'react-router';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { resetPluginRuntimeAssemblyBaseline } from '@/hooks/usePluginRuntimeManifest';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { PluginHostPage } from './PluginHostPage';

const v1 = `${env.apiBaseUrl}/admin/v1`;
const runtimeUrl = `${v1}/plugins/runtime`;
const sha = 'a'.repeat(64);

function runtimePlugin(overrides: Record<string, unknown> = {}) {
  return {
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
    active_release_id: 'release-a',
    ...overrides,
  };
}

function mockRuntime(plugins: unknown[] = [runtimePlugin()]) {
  server.use(
    http.get(runtimeUrl, () =>
      HttpResponse.json({
        code: 'OK',
        data: {
          assembly_release_id: 'release-a',
          assembly_sha256: sha,
          state_version: 1,
          authz_version: 1,
          generated_time: '2026-12-21T00:00:00Z',
          plugins,
        },
        request_id: 't',
      }),
    ),
  );
}

function renderHost(entry: string) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  const router = createMemoryRouter(
    [
      { path: '/plugin/:pluginCode/*', element: <PluginHostPage /> },
      { path: '/403', element: <div>无权限页</div> },
    ],
    { initialEntries: [entry] },
  );
  render(
    <QueryClientProvider client={queryClient}>
      <RouterProvider router={router} />
    </QueryClientProvider>,
  );
  return router;
}

describe('PluginHostPage', () => {
  afterEach(() => {
    clearToken();
    resetPluginRuntimeAssemblyBaseline();
  });

  it('renders the plugin index page when enabled and permitted', async () => {
    setToken('mock-admin-token');
    mockRuntime();
    renderHost('/plugin/sand-hello');

    expect(await screen.findByText('你好，插件')).toBeInTheDocument();
  });

  it('renders plugin-declared sub routes', async () => {
    setToken('mock-admin-token');
    mockRuntime();
    renderHost('/plugin/sand-hello/about');

    expect(await screen.findByText('关于你好插件')).toBeInTheDocument();
  });

  it('shows the not-installed 404 when the runtime manifest lacks the plugin', async () => {
    setToken('mock-admin-token');
    mockRuntime([]);
    renderHost('/plugin/sand-hello');

    expect(await screen.findByText('插件未安装')).toBeInTheDocument();
  });

  it('hides a disabled plugin even while its static module is still present', async () => {
    setToken('mock-admin-token');
    mockRuntime([runtimePlugin({ state: 'disabled' })]);
    renderHost('/plugin/sand-hello');

    expect(await screen.findByText('插件未安装')).toBeInTheDocument();
    expect(screen.queryByText('你好，插件')).not.toBeInTheDocument();
  });

  it('shows the not-installed 404 when the plugin has no frontend entry', async () => {
    setToken('mock-admin-token');
    mockRuntime([runtimePlugin({ frontend_entry: null })]);
    renderHost('/plugin/sand-hello');

    expect(await screen.findByText('插件未安装')).toBeInTheDocument();
    expect(screen.queryByText('你好，插件')).not.toBeInTheDocument();
  });

  it('redirects to /403 when the user lacks the plugin permission', async () => {
    setToken('mock-viewer-token');
    mockRuntime();
    const router = renderHost('/plugin/sand-hello');

    await waitFor(() => {
      expect(router.state.location.pathname).toBe('/403');
    });
  });

  it('shows the not-found 404 for an unregistered plugin code', async () => {
    setToken('mock-admin-token');
    mockRuntime([
      runtimePlugin({
        app: 'ghost-plugin',
        route_prefix: '/api/admin/v1/plugin/ghost-plugin/',
        frontend_route_prefix: '/plugin/ghost-plugin/',
        frontend_entry: 'ghost-plugin',
        menu_keys: [],
        extension_slots: [],
      }),
    ]);
    renderHost('/plugin/ghost-plugin');

    expect(await screen.findByText('插件页面不存在')).toBeInTheDocument();
  });

  it('degrades to a retryable error when the backend reports assembly mismatch', async () => {
    setToken('mock-admin-token');
    server.use(
      http.get(runtimeUrl, () =>
        HttpResponse.json(
          { code: 'ASSEMBLY_MISMATCH', message: '后台功能已更新，请刷新页面', request_id: 't' },
          { status: 409 },
        ),
      ),
    );
    renderHost('/plugin/sand-hello');

    expect(await screen.findByText('后台功能已更新，请刷新页面')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重试' })).toBeInTheDocument();
  });
});
