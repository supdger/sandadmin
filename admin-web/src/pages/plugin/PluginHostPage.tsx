import { Suspense, useMemo } from 'react';

import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Navigate, useParams, useRoutes } from 'react-router';

import { ErrorState } from '@/components/ErrorState';
import { Loading } from '@/components/Loading';
import { hasPermission } from '@/hooks/useCan';
import { useMe } from '@/hooks/useMe';
import { usePluginRuntimeManifest } from '@/hooks/usePluginRuntimeManifest';
import { PluginErrorBoundary } from '@/plugins/PluginErrorBoundary';
import { loadPluginModule } from '@/plugins/registry';

/**
 * 插件路由宿主：`/plugin/<code>/*` 统一落到这里。运行期清单是启用态唯一事实；
 * 插件停用、卸载或装配代次变化后，下一次清单刷新会立即从这里撤下页面。
 */
export function PluginHostPage() {
  const { t } = useTranslation('pluginHost');
  const { t: tSystemUpdate } = useTranslation('systemUpdate');
  const { pluginCode = '' } = useParams();
  const runtime = usePluginRuntimeManifest();
  const me = useMe();
  const runtimePlugin = useMemo(
    () => runtime.enabledPlugins.find((item) => item.app === pluginCode),
    [pluginCode, runtime.enabledPlugins],
  );
  const hasRuntimeFrontendEntry = Boolean(
    runtimePlugin &&
      runtimePlugin.frontend_entry !== null &&
      runtimePlugin.frontend_entry !== undefined,
  );
  const canLoadModule = Boolean(
    runtime.data && !runtime.isError && !runtime.versionMismatch && hasRuntimeFrontendEntry,
  );
  const pluginQuery = useQuery({
    queryKey: ['plugin', 'module', pluginCode],
    queryFn: () => loadPluginModule(pluginCode),
    staleTime: Number.POSITIVE_INFINITY,
    retry: false,
    enabled: canLoadModule,
  });
  const plugin = pluginQuery.data;
  const outlet = useRoutes(plugin?.routes ?? []);

  if (me.isPending || runtime.isPending) {
    return <Loading />;
  }

  if (runtime.versionMismatch) {
    return (
      <ErrorState
        kind="error"
        error={runtime.error}
        description={runtime.error ? undefined : tSystemUpdate('successRefresh')}
        onRetry={() => window.location.reload()}
      />
    );
  }

  if (runtime.isError) {
    return <ErrorState kind="error" error={runtime.error} onRetry={runtime.refresh} />;
  }

  if (!hasRuntimeFrontendEntry) {
    return (
      <ErrorState
        kind="404"
        title={t('notInstalled.title')}
        description={t('notInstalled.description')}
      />
    );
  }

  if (pluginQuery.isPending) {
    return <Loading />;
  }

  if (pluginQuery.isError) {
    return <ErrorState kind="error" error={pluginQuery.error} onRetry={() => void pluginQuery.refetch()} />;
  }

  if (!plugin) {
    return (
      <ErrorState
        kind="404"
        title={t('notFound.title')}
        description={t('notFound.description')}
      />
    );
  }

  if (plugin.permission && !hasPermission(me.data?.permissions ?? [], plugin.permission)) {
    return <Navigate to="/403" replace />;
  }

  return (
    <PluginErrorBoundary resetKeys={[pluginCode, runtime.data?.assembly_release_id]}>
      <Suspense fallback={<Loading />}>
        {outlet ?? (
          <ErrorState
            kind="404"
            title={t('notFound.title')}
            description={t('notFound.description')}
          />
        )}
      </Suspense>
    </PluginErrorBoundary>
  );
}
