import { adminGet, type AdminQuery } from '@/lib/adminClient';
import type { Id, Page } from './types';

export type AuditModuleKey =
  | 'user'
  | 'dept'
  | 'post'
  | 'role'
  | 'dict'
  | 'setting'
  | 'auth'
  | 'system';

export interface AuditChange {
  name: string;
  before: string;
  after: string;
}

export interface AuditLog {
  id: Id;
  actor_name: string;
  module: AuditModuleKey;
  action_text: string;
  target_label: string;
  succeeded: boolean;
  changes: AuditChange[];
  ip: string | null;
  location: string;
  device_label: string;
  create_time: string;
}

export interface AuditLogQuery extends AdminQuery {
  create_time_from?: string;
  create_time_to?: string;
  actor?: string;
  module?: AuditModuleKey;
  page?: number;
  page_size?: number;
}

export function listAuditLogs(query?: AuditLogQuery): Promise<Page<AuditLog>> {
  return adminGet<Page<AuditLog>>('/audit-logs', { query });
}
