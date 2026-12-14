import { adminDelete, adminGet, adminPost, adminPut, type AdminQuery } from '@/lib/adminClient';
import type { Id, Page } from './types';

export type SystemOptionType = 'text' | 'number' | 'boolean' | 'choice';
export type SystemOptionValue = string | number | boolean;

/** 系统配置项；choices 只在 value_type=choice 时有值。 */
export interface SystemOption {
  id: Id;
  key: string;
  label: string;
  group: 'security' | 'file' | 'notification' | 'task';
  value_type: SystemOptionType;
  value: SystemOptionValue;
  choices: string[];
  description: string | null;
  is_system: boolean;
  status: 'enabled' | 'disabled';
  update_time: string;
}

export interface SystemOptionWrite {
  key: string;
  label: string;
  group: SystemOption['group'];
  value_type: SystemOptionType;
  value: SystemOptionValue;
  choices: string[];
  description: string | null;
}

export interface SystemOptionListQuery extends AdminQuery {
  keyword?: string;
  group?: SystemOption['group'];
  page?: number;
  page_size?: number;
}

export function listSystemOptions(query?: SystemOptionListQuery): Promise<Page<SystemOption>> {
  return adminGet<Page<SystemOption>>('/settings/options', { query });
}

export function createSystemOption(data: SystemOptionWrite): Promise<SystemOption> {
  return adminPost<SystemOption>('/settings/options', data);
}

export function updateSystemOption(id: Id, data: SystemOptionWrite): Promise<SystemOption> {
  return adminPut<SystemOption>(`/settings/options/${encodeURIComponent(id)}`, data);
}

export function updateSystemOptionStatus(id: Id, status: SystemOption['status']): Promise<SystemOption> {
  return adminPut<SystemOption>(`/settings/options/${encodeURIComponent(id)}/status`, { status });
}

export function deleteSystemOption(id: Id): Promise<unknown> {
  return adminDelete(`/settings/options/${encodeURIComponent(id)}`);
}
