import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { http, HttpResponse } from 'msw';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { resetPluginRuntimeAssemblyBaseline } from '@/hooks/usePluginRuntimeManifest';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import type {
  PluginExtensionComponent,
  PluginModule,
  ResolvedPluginExtension,
} from '@/plugins/registry';
import { PluginSlot, PluginSlotView } from './PluginSlot';

const runtimeUrl = `${env.apiBaseUrl}/admin/v1/plugins/runtime`;

function pluginModule(code: string): PluginModule {
  return { code, routes: [] };
}

function contribution(
  code: string,
  component: PluginExtensionComponent,
  overrides: Partial<ResolvedPluginExtension['contribution']> = {},
): ResolvedPluginExtension {
  const plugin = pluginModule(code);
  const item: ResolvedPluginExtension['contribution'] = { slot: 'workbench', component, ...overrides };
  return {
    plugin,
    contribution: item,
    extensionId: item.id ?? `${code.replaceAll('-', '_')}.${item.slot}`,
    priority: item.priority ?? 0,
  };
}

function mockRuntime(
  extensionSlots: string[] = ['sand_hello.workbench_card'],
  onRequest?: () => void,
) {
  server.use(
    http.get(runtimeUrl, () => {
      onRequest?.();
      return HttpResponse.json({
        code: 'OK',
        data: {
          assembly_release_id: 'release-a',
          assembly_sha256: 'a'.repeat(64),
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
              extension_slots: extensionSlots,
              active_release_id: 'release-a',
            },
          ],
        },
        request_id: 't',
      });
    }),
  );
}

function wrapper({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

describe('PluginSlotView', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('renders nothing when there is no contribution', () => {
    const { container } = render(<PluginSlotView name="workbench" contributions={[]} />);
    expect(container.firstChild).toBeNull();
  });

  it('shows an isolated retryable card when a contribution module fails to load', () => {
    const onRetry = vi.fn();
    render(
      <PluginSlotView
        name="workbench"
        contributions={[]}
        failures={[{ key: 'sand-bad', onRetry }]}
      />,
    );

    fireEvent.click(screen.getByRole('button', { name: '重试' }));
    expect(onRetry).toHaveBeenCalledTimes(1);
    expect(screen.getByText('出了点问题')).toBeInTheDocument();
  });

  it('isolates one broken contribution and keeps the other contribution visible', () => {
    vi.spyOn(console, 'error').mockImplementation(() => {});
    function Broken(): ReactNode {
      throw new Error('bad extension');
    }
    function Good() {
      return <div>正常扩展</div>;
    }

    render(
      <PluginSlotView
        name="workbench"
        contributions={[contribution('sand-bad', Broken), contribution('sand-good', Good)]}
      />,
    );

    expect(screen.getByText('出了点问题')).toBeInTheDocument();
    expect(screen.getByText('正常扩展')).toBeInTheDocument();
  });
});

describe('PluginSlot', () => {
  afterEach(() => {
    clearToken();
    resetPluginRuntimeAssemblyBaseline();
  });

  it('renders an enabled plugin contribution from the runtime manifest', async () => {
    setToken('mock-admin-token');
    mockRuntime();
    render(<PluginSlot name="workbench" />, { wrapper });

    expect(await screen.findByText('你好插件工作台卡片')).toBeInTheDocument();
  });

  it('renders nothing when the runtime manifest does not declare the slot', async () => {
    setToken('mock-admin-token');
    let runtimeRequests = 0;
    mockRuntime([], () => {
      runtimeRequests += 1;
    });
    const { container } = render(<PluginSlot name="workbench" />, { wrapper });

    await waitFor(() => expect(runtimeRequests).toBe(1));
    await act(async () => {});
    expect(container.firstChild).toBeNull();
  });
});
