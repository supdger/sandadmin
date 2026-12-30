import { Suspense } from 'react';

import { useQueries } from '@tanstack/react-query';

import { useMe } from '@/hooks/useMe';
import { usePluginRuntimeManifest } from '@/hooks/usePluginRuntimeManifest';
import { PluginErrorBoundary, PluginErrorFallback } from '@/plugins/PluginErrorBoundary';
import {
  loadPluginModule,
  resolvePluginSlotContributions,
  type PluginModule,
  type ResolvedPluginExtension,
} from '@/plugins/registry';

export interface PluginSlotProps {
  /** 标准槽位名，如 workbench、settings、profile。 */
  name: string;
  className?: string;
}

export interface PluginSlotFailure {
  key: string;
  onRetry: () => void;
}

export interface PluginSlotViewProps extends PluginSlotProps {
  contributions: ResolvedPluginExtension[];
  assemblyReleaseId?: string;
  failures?: PluginSlotFailure[];
}

export function PluginSlotView({
  name,
  className,
  contributions,
  assemblyReleaseId,
  failures = [],
}: PluginSlotViewProps) {
  if (contributions.length === 0 && failures.length === 0) {
    return null;
  }

  return (
    <div className={className} data-plugin-slot={name}>
      {failures.map((failure) => (
        <PluginErrorFallback key={failure.key} onRetry={failure.onRetry} />
      ))}
      {contributions.map((item) => {
        const ContributionComponent = item.contribution.component;
        return (
          <PluginErrorBoundary
            key={`${item.plugin.code}:${item.extensionId}`}
            resetKeys={[assemblyReleaseId, item.plugin.code, item.extensionId]}
          >
            <Suspense fallback={null}>
              <ContributionComponent slot={name} pluginCode={item.plugin.code} />
            </Suspense>
          </PluginErrorBoundary>
        );
      })}
    </div>
  );
}

function runtimeDeclaresSlotHint(extensionSlots: string[], slot: string): boolean {
  return extensionSlots.some((extensionId) => {
    if (extensionId === slot) {
      return true;
    }
    const separatorIndex = extensionId.indexOf('.');
    if (separatorIndex < 0) {
      return false;
    }
    const tail = extensionId.slice(separatorIndex + 1);
    return tail === slot || tail.startsWith(`${slot}_`) || tail.startsWith(`${slot}.`);
  });
}

/**
 * 通用插件扩展槽。没有可见贡献、清单未就绪或版本不匹配时返回 null，
 * 不在宿主页面留下空占位；单个贡献异常由独立错误边界隔离。
 *
 * 示例：`<PluginSlot name="workbench" />`；settings、profile 等标准槽位同一用法。
 */
export function PluginSlot({ name, className }: PluginSlotProps) {
  const runtime = usePluginRuntimeManifest();
  const me = useMe();

  const canLoadExtensions = Boolean(runtime.data && !runtime.isError && !runtime.versionMismatch);
  const extensionPlugins = canLoadExtensions
    ? runtime.enabledPlugins.filter((plugin) => plugin.extension_slots.length > 0)
    : [];
  const moduleQueries = useQueries({
    queries: extensionPlugins.map((plugin) => ({
      queryKey: ['plugin', 'module', plugin.app],
      queryFn: () => loadPluginModule(plugin.app),
      staleTime: Number.POSITIVE_INFINITY,
      retry: false,
    })),
  });

  const pluginModules: PluginModule[] = [];
  for (const query of moduleQueries) {
    if (query.data) {
      pluginModules.push(query.data);
    }
  }
  const contributions = canLoadExtensions
    ? resolvePluginSlotContributions(
        name,
        runtime.enabledPlugins,
        me.data?.permissions ?? [],
        pluginModules,
      )
    : [];
  const failures: PluginSlotFailure[] = [];
  for (const [index, query] of moduleQueries.entries()) {
    const runtimePlugin = extensionPlugins[index];
    if (
      query.isError &&
      runtimePlugin &&
      runtimeDeclaresSlotHint(runtimePlugin.extension_slots, name)
    ) {
      failures.push({
        key: runtimePlugin.app,
        onRetry: () => void query.refetch(),
      });
    }
  }

  return (
    <PluginSlotView
      name={name}
      className={className}
      contributions={contributions}
      failures={failures}
      assemblyReleaseId={runtime.data?.assembly_release_id}
    />
  );
}
