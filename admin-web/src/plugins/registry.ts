import type { ComponentType, LazyExoticComponent } from 'react';
import type { RouteObject } from 'react-router';

import i18n from '@/i18n/i18n';
import { hasPermission } from '@/hooks/useCan';

/*
 * 插件前端收集点：每个插件一个子目录 `src/plugins/<code>/`，入口
 * `index.ts(x)` 默认导出 PluginModule。真实插件包里的
 * `plugin-web/<app>/` 内容由构建期 `scripts/collect-plugin-pages.mjs`
 * 同步到这里。入口模块按需动态加载，避免一个插件的入口异常拖垮宿主。
 */
export interface PluginExtensionProps {
  slot: string;
  pluginCode: string;
}

export type PluginExtensionComponent =
  | ComponentType<PluginExtensionProps>
  | LazyExoticComponent<ComponentType<PluginExtensionProps>>;

export interface PluginExtensionContribution {
  /** 标准槽位名，如 workbench、settings、profile。 */
  slot: string;
  /** 运行清单里的完整扩展点标识；缺省按 `sand_<stem>.<slot>` 推导。 */
  id?: string;
  /** 数值大的排前面；缺省为 0。 */
  priority?: number;
  /** 数组要求全部满足。 */
  permission?: string | string[];
  component: PluginExtensionComponent;
}

export interface PluginModule {
  /** 插件编码，与目录名、菜单 `plugin` 字段、路由 `/plugin/<code>` 一致。 */
  code: string;
  /** 插件自声明的子路由，相对 `/plugin/<code>` 解析。 */
  routes: RouteObject[];
  /** 整个插件入口的权限码；数组要求全部满足（与宿主 useCan 语义一致）。 */
  permission?: string | string[];
  /** 扩展槽位贡献；是否显示仍由运行期清单与权限决定。 */
  extensions?: PluginExtensionContribution[];
  /** 按语言分包的词条，注册进 `plugin-<code>` 命名空间，不撞宿主 key。 */
  locales?: Record<string, Record<string, unknown>>;
}

type PluginEntry = { default: PluginModule };
type PluginLocaleEntry = { default: Record<string, unknown> };

const entryLoaders = import.meta.glob<PluginEntry>('./*/index.{ts,tsx}');
const localeEntries = import.meta.glob<PluginLocaleEntry>('./*/locales/*.ts', { eager: true });

function codeFromEntryPath(path: string): string {
  return path.replace(/^\.\//, '').replace(/\/index\.tsx?$/, '');
}

function registerLocales(code: string, locales: Record<string, Record<string, unknown>>): void {
  for (const [lng, resources] of Object.entries(locales)) {
    i18n.addResourceBundle(lng, `plugin-${code}`, resources, true, true);
  }
}

// 菜单标题需要先于插件页面显示：词条是纯数据，单独 eager 收集；可执行入口仍 lazy。
for (const [path, entry] of Object.entries(localeEntries)) {
  const match = /^\.\/([^/]+)\/locales\/([^/]+)\.ts$/.exec(path);
  if (!match) {
    continue;
  }
  const [, code, lng] = match;
  registerLocales(code, { [lng]: entry.default });
}

const moduleCache = new Map<string, Promise<PluginModule | null>>();

function validatePluginEntry(code: string, entry: PluginEntry): PluginModule | null {
  const plugin = entry.default;
  if (!plugin || plugin.code !== code || !Array.isArray(plugin.routes)) {
    return null;
  }
  if (plugin.locales) {
    registerLocales(code, plugin.locales);
  }
  return plugin;
}

/** 按需加载一个插件入口；加载失败后清掉 Promise 缓存，调用方重试可重新拉取。 */
export function loadPluginModule(code: string): Promise<PluginModule | null> {
  const path = `./${code}/index.tsx`;
  const loader = entryLoaders[path] ?? entryLoaders[`./${code}/index.ts`];
  if (!loader) {
    return Promise.resolve(null);
  }

  const cached = moduleCache.get(code);
  if (cached) {
    return cached;
  }
  const loaded = loader()
    .then((entry) => validatePluginEntry(code, entry))
    .catch((error: unknown) => {
      moduleCache.delete(code);
      throw error;
    });
  moduleCache.set(code, loaded);
  return loaded;
}

export function listPluginCodes(): string[] {
  return Object.keys(entryLoaders).map(codeFromEntryPath).sort();
}

export interface RuntimeExtensionSource {
  app: string;
  extension_slots: string[];
}

export interface ResolvedPluginExtension {
  plugin: PluginModule;
  contribution: PluginExtensionContribution;
  extensionId: string;
  priority: number;
}

export function pluginStem(code: string): string {
  const stem = code.startsWith('sand-') ? code.slice(5) : code;
  return stem.replaceAll('-', '_');
}

export function extensionContributionId(
  pluginCode: string,
  contribution: PluginExtensionContribution,
): string {
  return contribution.id ?? `sand_${pluginStem(pluginCode)}.${contribution.slot}`;
}

function runtimeDeclaresExtension(
  runtimePlugin: RuntimeExtensionSource,
  contribution: PluginExtensionContribution,
  extensionId: string,
): boolean {
  return (
    runtimePlugin.extension_slots.includes(extensionId) ||
    runtimePlugin.extension_slots.includes(contribution.slot)
  );
}

/**
 * 求某个槽位的可见贡献：运行清单必须声明该扩展点，权限必须满足；
 * 排序按 priority 从大到小，再用插件编码与扩展点标识稳定排序。
 */
export function resolvePluginSlotContributions(
  slot: string,
  runtimePlugins: RuntimeExtensionSource[],
  grantedPermissions: string[],
  pluginModules: PluginModule[],
): ResolvedPluginExtension[] {
  const runtimeByApp = new Map(runtimePlugins.map((plugin) => [plugin.app, plugin]));
  const resolved: ResolvedPluginExtension[] = [];

  for (const plugin of pluginModules) {
    const runtimePlugin = runtimeByApp.get(plugin.code);
    if (!runtimePlugin) {
      continue;
    }
    for (const contribution of plugin.extensions ?? []) {
      if (contribution.slot !== slot) {
        continue;
      }
      const extensionId = extensionContributionId(plugin.code, contribution);
      if (!runtimeDeclaresExtension(runtimePlugin, contribution, extensionId)) {
        continue;
      }
      if (contribution.permission && !hasPermission(grantedPermissions, contribution.permission)) {
        continue;
      }
      resolved.push({
        plugin,
        contribution,
        extensionId,
        priority: contribution.priority ?? 0,
      });
    }
  }

  return resolved.sort(
    (a, b) =>
      b.priority - a.priority ||
      a.plugin.code.localeCompare(b.plugin.code) ||
      a.extensionId.localeCompare(b.extensionId),
  );
}
