import { useEffect, useMemo } from 'react';

import { useQuery, useQueryClient, type UseQueryResult } from '@tanstack/react-query';
import { z } from 'zod';

import { adminGet, isAdminApiError, subscribeAuthzVersion } from '@/lib/adminClient';

const pluginRuntimeItemSchema = z.strictObject({
  app: z.string().regex(/^[a-z0-9]+(-[a-z0-9]+)*$/),
  version: z.string(),
  state: z.enum(['installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken']),
  derived_state: z.enum(['ready', 'draining', 'blocked', 'files_missing', 'assembly_mismatch', 'recovery_required']),
  state_version: z.number().int().nonnegative(),
  route_prefix: z.string(),
  frontend_route_prefix: z.string(),
  frontend_entry: z.string().nullable().optional(),
  menu_keys: z.array(z.string()),
  extension_slots: z.array(z.string()),
  active_release_id: z.string().nullable().optional(),
});

const pluginRuntimeManifestSchema = z.strictObject({
  assembly_release_id: z.string(),
  assembly_sha256: z.string().regex(/^[a-f0-9]{64}$/),
  state_version: z.number().int().nonnegative(),
  authz_version: z.number().int().nonnegative(),
  generated_time: z.string(),
  plugins: z.array(pluginRuntimeItemSchema),
});

export type PluginRuntimeItem = z.infer<typeof pluginRuntimeItemSchema>;
export type PluginRuntimeManifest = z.infer<typeof pluginRuntimeManifestSchema>;

export const PLUGIN_RUNTIME_QUERY_KEY = ['plugins', 'runtime'] as const;
export const PLUGIN_RUNTIME_REFETCH_INTERVAL_MS = 5_000;

export function getPluginRuntimeManifest(): Promise<PluginRuntimeManifest> {
  return adminGet<PluginRuntimeManifest>('/plugins/runtime', {
    schema: pluginRuntimeManifestSchema,
  });
}

function assemblyFingerprint(manifest: PluginRuntimeManifest): string {
  return `${manifest.assembly_release_id}:${manifest.assembly_sha256}`;
}

let baselineAssemblyFingerprint: string | null = null;

async function fetchObservedRuntimeManifest(): Promise<PluginRuntimeManifest> {
  const manifest = await getPluginRuntimeManifest();
  baselineAssemblyFingerprint ??= assemblyFingerprint(manifest);
  return manifest;
}

/** 测试钩子：不同装配代次用例之间重置基线。 */
export function resetPluginRuntimeAssemblyBaseline(): void {
  baselineAssemblyFingerprint = null;
}

export interface UsePluginRuntimeManifestOptions {
  /** 默认 5 秒兜底刷新；测试可传 false 关闭轮询。 */
  refetchInterval?: number | false;
}

export type PluginRuntimeManifestResult = UseQueryResult<PluginRuntimeManifest> & {
  /** 当前打开的前端包落后于后端装配代次，或后端明确报出版本不匹配。 */
  versionMismatch: boolean;
  enabledPlugins: PluginRuntimeItem[];
  refresh: () => void;
};

/**
 * 运行期插件清单。清单本身按 5 秒兜底刷新；权限版本变化时立即失效，
 * 页面和扩展点只消费这里的启用态，不拿静态构建产物当运行事实。
 */
export function usePluginRuntimeManifest(
  options: UsePluginRuntimeManifestOptions = {},
): PluginRuntimeManifestResult {
  const queryClient = useQueryClient();
  const query = useQuery({
    queryKey: PLUGIN_RUNTIME_QUERY_KEY,
    queryFn: fetchObservedRuntimeManifest,
    staleTime: 0,
    refetchInterval: options.refetchInterval ?? PLUGIN_RUNTIME_REFETCH_INTERVAL_MS,
    refetchOnWindowFocus: true,
  });

  useEffect(
    () =>
      subscribeAuthzVersion(() => {
        void queryClient.invalidateQueries({ queryKey: PLUGIN_RUNTIME_QUERY_KEY });
      }),
    [queryClient],
  );

  const enabledPlugins = useMemo(
    () =>
      (query.data?.plugins ?? []).filter(
        (plugin) =>
          plugin.state === 'enabled' &&
          plugin.derived_state === 'ready' &&
          (!plugin.active_release_id || plugin.active_release_id === query.data?.assembly_release_id),
      ),
    [query.data],
  );

  const versionMismatch = Boolean(
    query.data &&
      baselineAssemblyFingerprint &&
      assemblyFingerprint(query.data) !== baselineAssemblyFingerprint,
  ) || (isAdminApiError(query.error) && query.error.code === 'ASSEMBLY_MISMATCH');

  return {
    ...query,
    enabledPlugins,
    versionMismatch,
    refresh: () => {
      void queryClient.invalidateQueries({ queryKey: PLUGIN_RUNTIME_QUERY_KEY });
    },
  };
}
