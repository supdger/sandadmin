import type {
  LifecycleRequestStatus,
  Plugin,
  PluginDatabaseDriver,
  PluginMarketItem,
  PluginsOverview,
} from '@/api/v1/plugins';

export type CompatibilityStatus = 'compatible' | 'incompatible' | 'unknown';

export interface CompatibilityView {
  status: CompatibilityStatus;
  reason: string | null;
  missingExtensions: string[];
  hostDriver: PluginDatabaseDriver | null;
  hostVersion: string | null;
}

/** 数据库兼容结论：优先用服务端结论；缺结论时只按 manifest.databases 与宿主驱动保守判断。 */
export function compatibilityOf(
  item: Plugin | PluginMarketItem,
  overview: PluginsOverview | undefined,
): CompatibilityView {
  const direct = item.compatibility;
  const hostDriver = direct?.host_driver ?? overview?.database_driver ?? null;
  const hostVersion = direct?.host_version ?? overview?.database_version ?? null;
  const missingExtensions = direct?.missing_extensions ?? [];
  const reason = direct?.reason ?? item.incompatible_reason ?? null;
  if (direct?.compatible === false) {
    return { status: 'incompatible', reason, missingExtensions, hostDriver, hostVersion };
  }
  if (direct?.compatible === true) {
    return { status: 'compatible', reason, missingExtensions, hostDriver, hostVersion };
  }
  if (item.databases && item.databases.length > 0 && hostDriver) {
    return item.databases.includes(hostDriver)
      ? { status: 'compatible', reason, missingExtensions, hostDriver, hostVersion }
      : { status: 'incompatible', reason, missingExtensions, hostDriver, hostVersion };
  }
  return { status: 'unknown', reason, missingExtensions, hostDriver, hostVersion };
}

export function isRequestRunning(status: LifecycleRequestStatus | null | undefined): boolean {
  return status === 'queued' || status === 'running' || status === 'recovering';
}

export function isPluginInstalled(item: Plugin | PluginMarketItem): boolean {
  return item.state !== 'uninstalled' || ('installed' in item && item.installed === true);
}

export function isPluginEnabled(item: Plugin | PluginMarketItem): boolean {
  return item.state === 'enabled' || item.state === 'installed';
}

export function isPluginDisabled(item: Plugin | PluginMarketItem): boolean {
  return item.state === 'disabled' || item.state === 'uninstalled';
}

export function pluginNeedsRecovery(item: Plugin | PluginMarketItem): boolean {
  return item.state === 'broken' || item.derived_state === 'recovery_required';
}

export function pluginHasDiagnostic(item: Plugin | PluginMarketItem): boolean {
  return (
    item.state === 'broken' ||
    item.derived_state === 'files_missing' ||
    item.derived_state === 'assembly_mismatch' ||
    item.derived_state === 'recovery_required'
  );
}

/** 依赖清单只展示接口返回的事实；空对象与缺字段都视为无必须依赖。 */
export function requiredDependencies(item: Plugin | PluginMarketItem): string[] {
  return Object.entries(item.requires ?? {}).map(([code, version]) => `${code} ${version}`);
}

export function optionalDependencies(item: Plugin | PluginMarketItem): string[] {
  return Object.entries(item.optional_requires ?? {}).map(([code, version]) => `${code} ${version}`);
}
