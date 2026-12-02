import { adminGet } from '@/lib/adminClient';

/** 已安装插件的生产查看项；`code` 只做内部键，不上界面。 */
export interface ProductionPlugin {
  code: string;
  /** 中文名。 */
  name: string;
  /** 一句话用途。 */
  purpose: string;
  version: string;
  /** 要求的底座版本范围白话，如「底座 1.0 到 1 系列版本」；不用 1.x 一类通配写法。 */
  requires_base: string;
  run_state: 'running' | 'abnormal';
  /** 使用说明 markdown，页面消毒后渲染。 */
  guide_markdown: string;
}

/** GET /production/status 返回：系统版本区 + 已安装插件列表。 */
export interface ProductionStatus {
  current_version: string;
  /** 有更新时为最新版本号，没有为 null。 */
  latest_version: string | null;
  update_available: boolean;
  plugins: ProductionPlugin[];
}

export function getProductionStatus(): Promise<ProductionStatus> {
  return adminGet<ProductionStatus>('/production/status');
}
