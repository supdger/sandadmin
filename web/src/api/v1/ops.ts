import { adminDownload, adminGet, adminPost, adminUpload, type AdminQuery, type DownloadedFile } from '@/lib/adminClient';
import type { EmptyResult, Id, Page, TaskState } from './types';

export type TransferKind = 'config' | 'dictionary' | 'all';
export type TransferState = 'queued' | 'running' | 'succeeded' | 'failed' | 'cancelled';
export type ImportChangeType = 'create' | 'update' | 'delete' | 'unchanged';
export type ImportIssueLevel = 'error' | 'warning';

export interface TransferTask {
  id: Id;
  kind: TransferKind;
  state: TransferState;
  file_name: string | null;
  create_time: string;
  finish_time: string | null;
  error_message: string | null;
}

export interface ImportIssue {
  line_no: number | null;
  field: string | null;
  level: ImportIssueLevel;
  message: string;
}

export interface ImportDiffItem {
  id: Id;
  target_type: 'config' | 'dictionary';
  target_key: string;
  change_type: ImportChangeType;
  before: unknown;
  after: unknown;
  issues: ImportIssue[];
}

export interface ImportPrecheck {
  batch_id: Id;
  file_name: string;
  row_count: number;
  change_count: number;
  issue_count: number;
  expires_time: string;
  items: ImportDiffItem[];
}

export interface OpsTaskRun {
  id: Id;
  type: string;
  state: TaskState;
  progress: number | null;
  stage: string | null;
  attempt: number;
  max_attempts: number;
  available_time: string | null;
  dead_letter_time: string | null;
  error_message: string | null;
  create_time: string;
  start_time: string | null;
  finish_time: string | null;
}

export interface OpsTaskLog {
  id: Id;
  task_id: Id;
  level: 'debug' | 'info' | 'warning' | 'error';
  message: string;
  create_time: string;
}

export interface OpsSchedule {
  code: string;
  name: string;
  state: 'enabled' | 'disabled';
  schedule_text: string;
  next_run_time: string | null;
  last_run_time: string | null;
  last_state: TaskState | null;
}

export interface ApiKeyItem {
  id: Id;
  key_id: string;
  name: string;
  scopes: string[];
  state: 'active' | 'rotating' | 'revoked';
  create_time: string;
  expire_time: string | null;
  last_used_time: string | null;
}

export interface IssuedApiKey {
  key: ApiKeyItem;
  secret: string;
}

export interface WebhookDelivery {
  id: Id;
  subscription_id: Id;
  topic: string;
  target_url: string;
  state: 'queued' | 'delivering' | 'succeeded' | 'failed' | 'blocked';
  response_status: number | null;
  attempt: number;
  error_message: string | null;
  create_time: string;
  finish_time: string | null;
}

export type PluginLifecycleState = 'installed' | 'enabled' | 'disabled' | 'upgrading' | 'failed';

export interface PluginEcosystemItem {
  code: string;
  name: string;
  version: string;
  state: PluginLifecycleState;
  dependencies: Record<string, string>;
  dependents: string[];
  lifecycle_message: string | null;
  update_time: string | null;
}

export interface PluginDependencyRow {
  code: string;
  requires_host: string;
  requires_php: string;
  dependencies: Record<string, string>;
  compatible: boolean;
  problems: string[];
}

export interface PageQuery extends AdminQuery {
  page?: number;
  page_size?: number;
}

export const opsApi = {
  listExports(query?: PageQuery & { kind?: TransferKind }) {
    return adminGet<Page<TransferTask>>('/ops/config-transfers/exports', { query });
  },
  createExport(data: { kind: TransferKind; config_keys?: string[]; dict_types?: string[] }) {
    return adminPost<TransferTask>('/ops/config-transfers/exports', data);
  },
  downloadExport(taskId: Id): Promise<DownloadedFile> {
    return adminDownload(`/ops/config-transfers/exports/${encodeURIComponent(taskId)}/download`);
  },
  precheckImport(file: File) {
    const form = new FormData();
    form.append('file', file);
    return adminUpload<ImportPrecheck>('/ops/config-transfers/imports/precheck', form);
  },
  confirmImport(batchId: Id) {
    return adminPost<TransferTask>(`/ops/config-transfers/imports/${encodeURIComponent(batchId)}/confirm`, {});
  },

  listTaskRuns(query?: PageQuery & { state?: TaskState | 'dead'; type?: string }) {
    return adminGet<Page<OpsTaskRun>>('/ops/task-runs', { query });
  },
  listTaskLogs(taskId: Id) {
    return adminGet<{ items: OpsTaskLog[] }>(`/ops/task-runs/${encodeURIComponent(taskId)}/logs`);
  },
  retryDeadTask(taskId: Id) {
    return adminPost<OpsTaskRun>(`/ops/task-runs/${encodeURIComponent(taskId)}/retry`, {});
  },
  listSchedules(query?: PageQuery) {
    return adminGet<Page<OpsSchedule>>('/ops/schedules', { query });
  },

  listApiKeys(query?: PageQuery) {
    return adminGet<Page<ApiKeyItem>>('/ops/open-platform/api-keys', { query });
  },
  issueApiKey(data: { name: string; scopes: string[]; expire_time?: string | null }) {
    return adminPost<IssuedApiKey>('/ops/open-platform/api-keys', data);
  },
  rotateApiKey(keyId: Id) {
    return adminPost<IssuedApiKey>(`/ops/open-platform/api-keys/${encodeURIComponent(keyId)}/rotate`, {});
  },
  revokeApiKey(keyId: Id) {
    return adminPost<EmptyResult>(`/ops/open-platform/api-keys/${encodeURIComponent(keyId)}/revoke`, {});
  },
  listWebhookDeliveries(query?: PageQuery & { state?: WebhookDelivery['state'] }) {
    return adminGet<Page<WebhookDelivery>>('/ops/open-platform/webhook-deliveries', { query });
  },

  listPluginEcosystem(query?: PageQuery) {
    return adminGet<Page<PluginEcosystemItem>>('/ops/plugins/installed', { query });
  },
  dependencyMatrix() {
    return adminGet<{ items: PluginDependencyRow[] }>('/ops/plugins/dependency-matrix');
  },
  enablePlugin(code: string) {
    return adminPost<PluginEcosystemItem>(`/ops/plugins/${encodeURIComponent(code)}/enable`, {});
  },
  disablePlugin(code: string) {
    return adminPost<PluginEcosystemItem>(`/ops/plugins/${encodeURIComponent(code)}/disable`, {});
  },
};
