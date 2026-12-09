import { adminGet } from '@/lib/adminClient';

export type ServiceState = 'normal' | 'warning' | 'danger';

export type ServiceKey = 'database' | 'cache' | 'queue' | 'storage';

/** 服务监控单项；名称不走接口，由语言包按 key 出中文。 */
export interface ServiceMonitorItem {
  key: ServiceKey;
  state: ServiceState;
  summary: string;
  suggestion: string;
  checked_time: string;
}

export interface ServiceMonitorReport {
  items: ServiceMonitorItem[];
}

export function getServiceMonitor(): Promise<ServiceMonitorReport> {
  return adminGet<ServiceMonitorReport>('/service-monitor');
}
