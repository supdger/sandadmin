import { adminGet, adminPost, adminUpload } from '@/lib/adminClient';
import type { RequestAccepted } from './lifecycle';
import type { TaskState } from './types';

/** N00 冻结的插件持久生命周期状态；`installed` 只作旧接口输入兼容，不再作为新状态展示。 */
export type PluginLifecycleState =
  | 'installing'
  | 'disabled'
  | 'enabled'
  | 'upgrading'
  | 'uninstalling'
  | 'uninstalled'
  | 'broken';

export type PluginState = PluginLifecycleState | 'installed';

/** N00 冻结的派生运行状态；只用于诊断展示。 */
export type DerivedRuntimeState =
  | 'ready'
  | 'draining'
  | 'blocked'
  | 'files_missing'
  | 'assembly_mismatch'
  | 'recovery_required';

export type LifecycleRequestStatus =
  | 'queued'
  | 'running'
  | 'succeeded'
  | 'failed'
  | 'recovering'
  | 'cancelled';

export type LifecycleActionKind =
  | 'install'
  | 'upgrade'
  | 'enable'
  | 'disable'
  | 'uninstall'
  | 'recover'
  | 'purge_offline';

export type LifecycleActorType = 'user' | 'cli' | 'deployment';
export type PluginDatabaseDriver = 'pgsql' | 'mysql';

/** N00 错误目录中插件生命周期、网页通道与二次验证相关错误码；只用于分支判断，不直接展示。 */
export const PLUGIN_ERROR_CODES = {
  PLUGIN_NOT_FOUND: 'PLUGIN_NOT_FOUND',
  PLUGIN_ALREADY_INSTALLED: 'PLUGIN_ALREADY_INSTALLED',
  PLUGIN_NOT_INSTALLED: 'PLUGIN_NOT_INSTALLED',
  PLUGIN_BUSY: 'PLUGIN_BUSY',
  PLUGIN_PACKAGE_INVALID: 'PLUGIN_PACKAGE_INVALID',
  PLUGIN_CONTRACT_CONFLICT: 'PLUGIN_CONTRACT_CONFLICT',
  PLUGIN_OPERATION_FORBIDDEN: 'PLUGIN_OPERATION_FORBIDDEN',
  PLUGIN_DISABLED: 'PLUGIN_DISABLED',
  PLUGIN_BROKEN: 'PLUGIN_BROKEN',
  PLUGIN_RECOVERY_REQUIRED: 'PLUGIN_RECOVERY_REQUIRED',
  PLUGIN_STATE_TRANSITION_INVALID: 'PLUGIN_STATE_TRANSITION_INVALID',
  PLUGIN_ALREADY_ENABLED: 'PLUGIN_ALREADY_ENABLED',
  PLUGIN_ALREADY_DISABLED: 'PLUGIN_ALREADY_DISABLED',
  PLUGIN_DB_INCOMPATIBLE: 'PLUGIN_DB_INCOMPATIBLE',
  PLUGIN_DB_EXTENSION_MISSING: 'PLUGIN_DB_EXTENSION_MISSING',
  PLUGIN_DEPENDENCY_MISSING: 'PLUGIN_DEPENDENCY_MISSING',
  PLUGIN_DEPENDENCY_BLOCKED: 'PLUGIN_DEPENDENCY_BLOCKED',
  PLUGIN_DOWNGRADE_FORBIDDEN: 'PLUGIN_DOWNGRADE_FORBIDDEN',
  PLUGIN_SIGNATURE_INVALID: 'PLUGIN_SIGNATURE_INVALID',
  PLUGIN_PURGE_FORBIDDEN: 'PLUGIN_PURGE_FORBIDDEN',
  PLUGIN_OWNERSHIP_VIOLATION: 'PLUGIN_OWNERSHIP_VIOLATION',
  PLUGIN_NAMESPACE_RESERVED: 'PLUGIN_NAMESPACE_RESERVED',
  PLUGIN_FILES_MISSING: 'PLUGIN_FILES_MISSING',
  ASSEMBLY_INTEGRITY_FAILED: 'ASSEMBLY_INTEGRITY_FAILED',
  ASSEMBLY_MISMATCH: 'ASSEMBLY_MISMATCH',
  CONNECTION_BUDGET_EXCEEDED: 'CONNECTION_BUDGET_EXCEEDED',
  SUDO_REQUIRED: 'SUDO_REQUIRED',
  SUDO_CHALLENGE_INVALID: 'SUDO_CHALLENGE_INVALID',
  SUDO_CHALLENGE_CONSUMED: 'SUDO_CHALLENGE_CONSUMED',
  WEB_CHANNEL_DISABLED: 'WEB_CHANNEL_DISABLED',
  NETWORK_BOUNDARY_REJECTED: 'NETWORK_BOUNDARY_REJECTED',
  LIFECYCLE_LEASE_LOST: 'LIFECYCLE_LEASE_LOST',
  DEPENDENCY_UNAVAILABLE: 'DEPENDENCY_UNAVAILABLE',
} as const;

export type PluginErrorCode = (typeof PLUGIN_ERROR_CODES)[keyof typeof PLUGIN_ERROR_CODES];

/** 插件管理页头信息（构建形态、网页申请通道与宿主数据库信息）。 */
export interface PluginsOverview {
  /** 网页上不能安装或升级，只显示版本信息。 */
  compiled: boolean;
  /** 未编译且超级管理员可网页安装/升级时为 true。 */
  package_ops_enabled: boolean;
  signature_required: boolean;
  /** N00 运行清单/启停契约是否已由后端提供；旧后端没有该字段。 */
  runtime_manifest_available?: boolean;
  /** 宿主数据库驱动与版本；用于市场兼容性展示。 */
  database_driver?: PluginDatabaseDriver | null;
  database_version?: string | null;
  state_version?: number;
}

export interface PluginDatabaseRequirement {
  min_version: string;
  extensions: {
    required: string[];
    optional: string[];
  };
}

/** 市场/详情接口可能直接给出的兼容性结论；没有时前端只按 databases 做保守判断。 */
export interface PluginCompatibility {
  compatible?: boolean;
  reason?: string | null;
  missing_extensions?: string[];
  host_driver?: PluginDatabaseDriver | null;
  host_version?: string | null;
}

export interface Plugin {
  id: string;
  /** 插件编码，路径参数 plugin_code 取此值。 */
  code: string;
  name: string;
  version: string;
  state: PluginState;
  /** N00 派生运行诊断状态。 */
  derived_state?: DerivedRuntimeState | null;
  /** 进行中生命周期申请的状态；无进行中申请为 null。 */
  task_state: TaskState | LifecycleRequestStatus | null;
  /** 上次安装/升级失败且已自动恢复。 */
  rolled_back: boolean;
  signature_verified: boolean;
  description: string | null;
  /** 菜单/权限/设置分类等清单摘要；结构随插件而定，读取时须做类型守卫。 */
  provides: Record<string, unknown> | null;
  install_time: string | null;
  state_version?: number;
  /** manifest.databases；空或缺失表示接口未提供，前端不猜。 */
  databases?: PluginDatabaseDriver[];
  database_requirements?: Partial<Record<PluginDatabaseDriver, PluginDatabaseRequirement>>;
  requires?: Record<string, string>;
  optional_requires?: Record<string, string>;
  compatibility?: PluginCompatibility;
  incompatible_reason?: string | null;
}

export interface PluginMarketItem extends Plugin {
  latest_version: string;
  installed: boolean;
  upgrade_available: boolean;
}

export interface PluginRuntimeItem {
  app: string;
  version: string;
  state: PluginLifecycleState;
  derived_state: DerivedRuntimeState;
  state_version: number;
  route_prefix: string;
  frontend_route_prefix: string;
  frontend_entry?: string | null;
  menu_keys: string[];
  extension_slots: string[];
  active_release_id?: string | null;
}

export interface PluginRuntimeManifest {
  assembly_release_id: string;
  assembly_sha256: string;
  state_version: number;
  authz_version: number;
  generated_time: string;
  plugins: PluginRuntimeItem[];
}

export interface PluginToggleRequest {
  expected_state_version?: number;
  reason?: string;
}

export interface LifecycleRequestRecord {
  request_id: string;
  request_hash: string;
  plugin_code?: string | null;
  target_version?: string | null;
  kind: LifecycleActionKind;
  status: LifecycleRequestStatus;
  stage_key: string;
  actor_type: LifecycleActorType;
  actor_ref: string;
  fence_token?: number | null;
  attempt_no: number;
  release_id?: string | null;
  previous_release_id?: string | null;
  migration_batch_id?: string | null;
  recovery_ref?: string | null;
  approval_id?: string | null;
  recovery_required: boolean;
  last_error_code?: string | null;
  create_time: string;
  update_time: string;
}

export type SudoOperation =
  | 'plugin_install'
  | 'plugin_upgrade'
  | 'plugin_enable'
  | 'plugin_disable'
  | 'plugin_uninstall';

export interface SudoChallengeRequest {
  operation: SudoOperation;
  plugin_code: string;
  target_version?: string | null;
  package_sha256?: string | null;
  request_hash: string;
}

export interface SudoChallengeResponse {
  challenge_id: string;
  methods: Array<'password' | 'totp'>;
  expires_at: string;
}

export interface SudoVerifyRequest {
  challenge_id: string;
  method: 'password' | 'totp';
  credential: string;
}

export interface SudoApprovalToken {
  approval_id: string;
  sudo_token: string;
  user_id: string;
  session_id: string;
  authz_version: number;
  operation: SudoOperation;
  plugin_code: string;
  target_version?: string | null;
  package_sha256?: string | null;
  request_hash: string;
  expires_at: string;
  consumed_at?: string | null;
}

export interface PluginWriteOptions {
  sudoToken?: string;
  idempotencyKey?: string;
}

function sudoHeaders(options?: PluginWriteOptions): Record<string, string> | undefined {
  return options?.sudoToken ? { 'X-Sudo-Token': options.sudoToken } : undefined;
}

export function getPluginsOverview(): Promise<PluginsOverview> {
  return adminGet<PluginsOverview>('/plugins/overview');
}

export function listMarketPlugins(): Promise<{ items: PluginMarketItem[] }> {
  return adminGet<{ items: PluginMarketItem[] }>('/plugins/market');
}

export function listInstalledPlugins(): Promise<{ items: Plugin[] }> {
  return adminGet<{ items: Plugin[] }>('/plugins/installed');
}

export function getPlugin(pluginCode: string): Promise<Plugin> {
  return adminGet<Plugin>(`/plugins/${encodeURIComponent(pluginCode)}`);
}

/** N00 目标契约：运行期启用插件清单。旧后端未落地时会以 404/业务错误如实抛出。 */
export function getPluginRuntimeManifest(): Promise<PluginRuntimeManifest> {
  return adminGet<PluginRuntimeManifest>('/plugins/runtime');
}

export function installPlugin(pluginCode: string, options?: PluginWriteOptions): Promise<RequestAccepted> {
  return adminPost<RequestAccepted>(`/plugins/${encodeURIComponent(pluginCode)}/install`, {}, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

export function upgradePlugin(pluginCode: string, options?: PluginWriteOptions): Promise<RequestAccepted> {
  return adminPost<RequestAccepted>(`/plugins/${encodeURIComponent(pluginCode)}/upgrade`, {}, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

/** 网页卸载永远保留业务数据；保留 purge_data=false 只是兼容旧运行接口的请求形状。 */
export function uninstallPlugin(pluginCode: string, options?: PluginWriteOptions): Promise<RequestAccepted> {
  return adminPost<RequestAccepted>(`/plugins/${encodeURIComponent(pluginCode)}/uninstall`, {
    purge_data: false,
  }, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

export function enablePlugin(
  pluginCode: string,
  body: PluginToggleRequest = {},
  options?: PluginWriteOptions,
): Promise<LifecycleRequestRecord> {
  return adminPost<LifecycleRequestRecord>(`/plugins/${encodeURIComponent(pluginCode)}/enable`, body, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

export function disablePlugin(
  pluginCode: string,
  body: PluginToggleRequest = {},
  options?: PluginWriteOptions,
): Promise<LifecycleRequestRecord> {
  return adminPost<LifecycleRequestRecord>(`/plugins/${encodeURIComponent(pluginCode)}/disable`, body, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

export function upgradeAllPlugins(options?: PluginWriteOptions): Promise<RequestAccepted> {
  return adminPost<RequestAccepted>('/plugins/upgrade-all', {}, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

export type PluginUploadMode = 'install' | 'upgrade';

export function uploadPluginPackage(
  file: File,
  mode: PluginUploadMode,
  pluginCode: string,
  options?: PluginWriteOptions,
): Promise<RequestAccepted> {
  const form = new FormData();
  form.append('package', file);
  form.append('mode', mode);
  form.append('plugin_code', pluginCode);
  return adminUpload<RequestAccepted>('/plugins/upload', form, {
    headers: sudoHeaders(options),
    idempotencyKey: options?.idempotencyKey,
  });
}

export function createSudoChallenge(body: SudoChallengeRequest): Promise<SudoChallengeResponse> {
  return adminPost<SudoChallengeResponse>('/security/sudo/challenges', body);
}

export function verifySudoChallenge(body: SudoVerifyRequest): Promise<SudoApprovalToken> {
  return adminPost<SudoApprovalToken>('/security/sudo/verify', body);
}

/** 生成 sudo 挑战绑定用的规范化 JSON 摘要。对象键排序，避免同义请求体得到不同摘要。 */
export function canonicalJson(value: unknown): string {
  if (value === null || typeof value === 'number' || typeof value === 'string' || typeof value === 'boolean') {
    return JSON.stringify(value);
  }
  if (Array.isArray(value)) {
    return `[${value.map((item) => canonicalJson(item)).join(',')}]`;
  }
  if (typeof value === 'object' && value !== null) {
    const entries = Object.entries(value as Record<string, unknown>)
      .filter(([, item]) => item !== undefined)
      .sort(([left], [right]) => (left < right ? -1 : left > right ? 1 : 0))
      .map(([key, item]) => `${JSON.stringify(key)}:${canonicalJson(item)}`);
    return `{${entries.join(',')}}`;
  }
  return 'null';
}

export async function sha256HexText(text: string): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
  return Array.from(new Uint8Array(digest)).map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

export async function sha256HexBytes(bytes: ArrayBuffer): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', bytes);
  return Array.from(new Uint8Array(digest)).map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

export function requestHashOf(body: unknown): Promise<string> {
  return sha256HexText(canonicalJson(body ?? {}));
}

export type PluginOperationKind =
  | LifecycleActionKind
  | 'upgrade_batch'
  | 'system_upgrade';

export interface PluginOperationItem {
  code: string;
  from_version: string | null;
  to_version: string | null;
  status: LifecycleRequestStatus;
}

/** 页面轮询使用的统一进度形态：兼容现运行旧字段与 N00 LifecycleRequestRecord。 */
export interface PluginOperation {
  id: string;
  kind: PluginOperationKind;
  plugin_code: string | null;
  target_version: string | null;
  status: LifecycleRequestStatus;
  stage_key: string | null;
  stage_text: string | null;
  progress: number | null;
  recovery_required: boolean;
  rolled_back: boolean;
  error_code: string | null;
  error_message: string | null;
  items: PluginOperationItem[] | null;
  create_time: string | null;
  update_time: string | null;
  finish_time: string | null;
}

function objectOf(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? value as Record<string, unknown>
    : null;
}

function stringOf(value: unknown): string | null {
  return typeof value === 'string' ? value : null;
}

function numberOf(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function booleanOf(value: unknown): boolean {
  return value === true;
}

function operationKindOf(value: unknown): PluginOperationKind {
  switch (value) {
    case 'install':
    case 'upgrade':
    case 'enable':
    case 'disable':
    case 'uninstall':
    case 'recover':
    case 'purge_offline':
      return value;
    case 'plugin_install':
      return 'install';
    case 'plugin_upgrade':
      return 'upgrade';
    case 'plugin_uninstall':
      return 'uninstall';
    case 'plugin_enable':
      return 'enable';
    case 'plugin_disable':
      return 'disable';
    case 'plugin_upgrade_batch':
      return 'upgrade_batch';
    case 'system_upgrade':
      return 'system_upgrade';
    default:
      throw new Error('生命周期申请类型不在冻结契约内');
  }
}

function operationStatusOf(value: unknown): LifecycleRequestStatus {
  switch (value) {
    case 'queued':
    case 'running':
    case 'succeeded':
    case 'failed':
    case 'recovering':
    case 'cancelled':
      return value;
    default:
      throw new Error('生命周期申请状态不在冻结契约内');
  }
}

function operationItemsOf(value: unknown): PluginOperationItem[] | null {
  if (!Array.isArray(value)) return null;
  const items: PluginOperationItem[] = [];
  for (const entry of value) {
    const record = objectOf(entry);
    if (!record) continue;
    items.push({
      code: stringOf(record.code) ?? '',
      from_version: stringOf(record.from_version),
      to_version: stringOf(record.to_version),
      status: operationStatusOf(record.status ?? record.state),
    });
  }
  return items;
}

/** 把生命周期查询返回值收窄成页面统一模型；不认识的缺失字段不伪造。 */
export function normalizePluginOperation(value: unknown): PluginOperation {
  const record = objectOf(value);
  if (!record) {
    throw new Error('生命周期申请响应不是对象');
  }
  const id = stringOf(record.request_id) ?? stringOf(record.id);
  if (!id) {
    throw new Error('生命周期申请响应缺少 request_id');
  }
  const status = operationStatusOf(record.status ?? record.state);
  return {
    id,
    kind: operationKindOf(record.kind),
    plugin_code: stringOf(record.plugin_code) ?? stringOf(record.target_code),
    target_version: stringOf(record.target_version) ?? stringOf(record.to_version),
    status,
    stage_key: stringOf(record.stage_key),
    stage_text: stringOf(record.stage),
    progress: numberOf(record.progress),
    recovery_required: booleanOf(record.recovery_required),
    rolled_back: booleanOf(record.rolled_back),
    error_code: stringOf(record.last_error_code) ?? stringOf(record.error_code),
    error_message: stringOf(record.error_message),
    items: operationItemsOf(record.items),
    create_time: stringOf(record.create_time),
    update_time: stringOf(record.update_time),
    finish_time: stringOf(record.finish_time),
  };
}

/** 操作进度查询；GET 必须只读，页面只轮询，不触发任何恢复/推进动作。 */
export async function getPluginOperation(requestId: string): Promise<PluginOperation> {
  const value = await adminGet<unknown>(`/lifecycle-requests/${encodeURIComponent(requestId)}`);
  return normalizePluginOperation(value);
}
