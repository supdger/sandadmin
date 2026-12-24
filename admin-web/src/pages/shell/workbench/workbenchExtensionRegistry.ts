import type { ComponentType } from 'react';

/** 宿主工作台开放的挂载位置；插件运行时装配层未来只映射这些名字。 */
export type WorkbenchSlotName = 'workbench.summary' | 'workbench.main' | 'workbench.sidebar';

export interface WorkbenchExtensionContribution {
  /** 插件内唯一的贡献标识。 */
  id: string;
  /** 贡献来源插件编码；只用于排序、排重与边界定位。 */
  plugin: string;
  slot: WorkbenchSlotName;
  component: ComponentType;
  /** 小值靠前；缺省为 100，同值按插件与标识稳定排序。 */
  order?: number;
}

type Listener = () => void;

const contributions = new Map<string, WorkbenchExtensionContribution>();
const listeners = new Set<Listener>();
const snapshots = new Map<WorkbenchSlotName, readonly WorkbenchExtensionContribution[]>();

function contributionKey(item: WorkbenchExtensionContribution): string {
  return `${item.plugin}:${item.slot}:${item.id}`;
}

function sortedSlotItems(slot: WorkbenchSlotName): readonly WorkbenchExtensionContribution[] {
  return [...contributions.values()]
    .filter((item) => item.slot === slot)
    .sort((a, b) => (a.order ?? 100) - (b.order ?? 100) || contributionKey(a).localeCompare(contributionKey(b)));
}

function emitChange(): void {
  snapshots.clear();
  for (const listener of listeners) {
    listener();
  }
}

export function subscribeWorkbenchExtensions(listener: Listener): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

export function readWorkbenchSlotSnapshot(slot: WorkbenchSlotName): readonly WorkbenchExtensionContribution[] {
  const cached = snapshots.get(slot);
  if (cached) {
    return cached;
  }
  const items = sortedSlotItems(slot);
  snapshots.set(slot, items);
  return items;
}

/**
 * 注册一个工作台贡献并返回注销函数。这里只提供宿主侧挂载机制；
 * 插件清单、权限与懒加载入口由插件运行时装配层负责接入。
 */
export function registerWorkbenchExtension(item: WorkbenchExtensionContribution): () => void {
  if (!item.id.trim() || !item.plugin.trim()) {
    throw new Error('Workbench extension id and plugin must not be empty');
  }
  const key = contributionKey(item);
  if (contributions.has(key)) {
    throw new Error(`Duplicate workbench extension: ${key}`);
  }
  contributions.set(key, item);
  emitChange();
  return () => {
    if (contributions.delete(key)) {
      emitChange();
    }
  };
}
