import { adminGet, type AdminQuery } from '@/lib/adminClient';
import type { Id, Page } from './types';

export interface AuditModuleOption {
  key: string;
  name: string;
}

export interface AuditModuleOptions {
  items: AuditModuleOption[];
}

export interface AuditChange {
  name: string;
  before: string;
  after: string;
}

export interface AuditLog {
  id: Id;
  actor_name: string;
  module: string;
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
  module?: string;
  page?: number;
  page_size?: number;
}

export function listAuditLogs(query?: AuditLogQuery): Promise<Page<AuditLog>> {
  return adminGet<Page<AuditLog>>('/audit-logs', { query });
}

export function listAuditModuleOptions(): Promise<AuditModuleOptions> {
  return adminGet<AuditModuleOptions>('/audit-logs/module-options');
}
