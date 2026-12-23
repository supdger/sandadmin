import { adminGet, type AdminQuery } from '@/lib/adminClient';
import type { Id, Page } from './types';

export type LogResult = 'success' | 'failed';

export interface LogListQuery extends AdminQuery {
  keyword?: string;
  result?: LogResult;
  start_time?: string;
  end_time?: string;
  page?: number;
  page_size?: number;
}

export interface LoginLogItem {
  id: Id;
  user_id: Id | null;
  username_input: string;
  succeeded: boolean;
  reason: string | null;
  ip: string | null;
  location: string;
  device_label: string;
  user_agent: string;
  login_time: string | null;
}

export interface AuditLogListQuery extends LogListQuery {
  module?: string;
}

export interface AuditLogItem {
  id: Id;
  actor_type: string;
  actor_id: Id | null;
  actor_name: string;
  module: string;
  action: string;
  action_text: string;
  target_type: string;
  target_id: string;
  target_label: string;
  succeeded: boolean;
  changes: Record<string, unknown> | null;
  ip: string | null;
  location: string;
  device_label: string;
  request_id: string;
  create_time: string | null;
}

export interface AuditModuleOption {
  key: string;
  name: string;
}

export function listLoginLogs(query?: LogListQuery): Promise<Page<LoginLogItem>> {
  return adminGet<Page<LoginLogItem>>('/login-logs', { query });
}

export function listAuditLogs(query?: AuditLogListQuery): Promise<Page<AuditLogItem>> {
  return adminGet<Page<AuditLogItem>>('/audit-logs', { query });
}

export function listAuditModuleOptions(): Promise<{ items: AuditModuleOption[] }> {
  return adminGet<{ items: AuditModuleOption[] }>('/audit-logs/module-options');
}
