import { env } from '@/config/env';
import { AdminApiError } from '@/lib/adminClient';
import { getToken } from '@/lib/authToken';

const BASE_PATH = '/plugins/sand-oa/v1';

export type OaLeaseStatus = 'vacant' | 'leased' | 'expiring' | 'self_use' | 'maintenance';
export type OaContractStatus = 'draft' | 'active' | 'renewed' | 'early_terminated' | 'expired' | 'terminated';

export interface OaAsset {
  id: string;
  asset_code: string;
  asset_name: string;
  asset_type: string;
  spatial_node_id: string | null;
  area: string | null;
  is_self_use: boolean;
  manual_lease_status: OaLeaseStatus | null;
  manual_status_reason: string | null;
  manual_status_by: string | null;
  manual_status_at: string | null;
  status: OaLeaseStatus;
  lease_status: OaLeaseStatus;
  automatic_status: OaLeaseStatus;
  color_semantic: string;
  remark: string | null;
  create_time: string;
  update_time: string | null;
}

export interface OaAssetWrite {
  asset_code: string;
  asset_name: string;
  asset_type: string;
  spatial_node_id?: string | null;
  area?: string | null;
  is_self_use?: boolean;
  remark?: string | null;
}

export interface OaContractAsset {
  id: string;
  contract_id: string;
  asset_id: string;
  spatial_node_id: string;
  item_start_date: string;
  item_end_date: string;
  released_at: string | null;
  asset_code?: string;
  asset_name?: string;
}

export interface OaContract {
  id: string;
  contract_no: string;
  tenant_name: string;
  tenant_contact: string | null;
  start_date: string;
  end_date: string;
  rent_amount: string;
  deposit_amount: string;
  contract_status: OaContractStatus;
  parent_contract_id: string | null;
  terminated_at: string | null;
  terminate_reason: string | null;
  remark: string | null;
  assets?: OaContractAsset[];
  create_time: string;
  update_time: string | null;
}

export interface OaContractWrite {
  contract_no: string;
  tenant_name: string;
  tenant_contact?: string | null;
  start_date: string;
  end_date: string;
  rent_amount: string;
  deposit_amount: string;
  asset_ids: string[];
  remark?: string | null;
}

export interface OaLog {
  id: string;
  asset_id: string | null;
  contract_id: string | null;
  action: string;
  old_status: string | null;
  new_status: string | null;
  reason: string | null;
  operator: string;
  create_time: string;
}

export interface OaPage<T> {
  items: T[];
  total: number;
  page: number;
  page_size: number;
}

interface SuccessEnvelope<T> {
  code: 'OK';
  data: T;
}

async function request<T>(method: string, path: string, body?: unknown, query?: Record<string, unknown>): Promise<T> {
  const base = `${env.apiBaseUrl.replace(/\/+$/, '')}${BASE_PATH}${path}`;
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query ?? {})) {
    if (value !== undefined && value !== null && value !== '') {
      params.set(key, String(value));
    }
  }
  const url = params.size ? `${base}?${params.toString()}` : base;
  const headers: Record<string, string> = {
    Accept: 'application/json',
    [env.csrfHeaderName]: env.csrfHeaderValue,
  };
  const token = getToken();
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
    headers['Idempotency-Key'] = crypto.randomUUID();
  }
  const response = await fetch(url, {
    method,
    headers,
    credentials: 'same-origin',
    body: body === undefined ? undefined : JSON.stringify(body),
  });
  const text = await response.text();
  let payload: unknown = null;
  try {
    payload = text ? JSON.parse(text) : null;
  } catch {
    payload = null;
  }
  if (!response.ok) {
    const error = (payload ?? {}) as { code?: string; message?: string; fields?: Record<string, string[]>; request_id?: string };
    throw new AdminApiError({
      code: error.code ?? 'INTERNAL_ERROR',
      message: error.message ?? '系统出了点问题，请稍后再试',
      fields: error.fields,
      httpStatus: response.status,
      requestId: error.request_id,
      method,
      url,
      system: response.status >= 500,
    });
  }
  const envelope = payload as SuccessEnvelope<T> | null;
  if (!envelope || envelope.code !== 'OK') {
    throw new AdminApiError({
      code: 'INTERNAL_ERROR',
      message: '系统出了点问题，请稍后再试',
      httpStatus: response.status,
      method,
      url,
      system: true,
    });
  }
  return envelope.data;
}

export function listOaAssets(query: Record<string, unknown>): Promise<OaPage<OaAsset>> {
  return request<OaPage<OaAsset>>('GET', '/assets', undefined, query);
}

export function createOaAsset(body: OaAssetWrite): Promise<OaAsset> {
  return request<OaAsset>('POST', '/assets', body);
}

export function updateOaAsset(id: string, body: OaAssetWrite): Promise<OaAsset> {
  return request<OaAsset>('PUT', `/assets/${encodeURIComponent(id)}`, body);
}

export function deleteOaAsset(id: string): Promise<object> {
  return request<object>('DELETE', `/assets/${encodeURIComponent(id)}`, {});
}

export function overrideOaLeaseStatus(id: string, leaseStatus: OaLeaseStatus | null, reason: string): Promise<unknown> {
  return request('POST', `/assets/${encodeURIComponent(id)}/lease-status`, {
    lease_status: leaseStatus,
    reason,
  });
}

export function listOaAssetLogs(id: string): Promise<{ items: OaLog[] }> {
  return request<{ items: OaLog[] }>('GET', `/assets/${encodeURIComponent(id)}/lease-status-logs`);
}

export function listOaContracts(query: Record<string, unknown>): Promise<OaPage<OaContract>> {
  return request<OaPage<OaContract>>('GET', '/contracts', undefined, query);
}

export function createOaContract(body: OaContractWrite): Promise<OaContract> {
  return request<OaContract>('POST', '/contracts', body);
}

export function updateOaContract(id: string, body: OaContractWrite): Promise<OaContract> {
  return request<OaContract>('PUT', `/contracts/${encodeURIComponent(id)}`, body);
}

export function deleteOaContract(id: string): Promise<object> {
  return request<object>('DELETE', `/contracts/${encodeURIComponent(id)}`, {});
}

export function transitionOaContract(id: string, action: string, body: Record<string, unknown> = {}): Promise<OaContract> {
  return request<OaContract>('POST', `/contracts/${encodeURIComponent(id)}/transitions/${encodeURIComponent(action)}`, body);
}

export function getRoomLeaseStatus(nodeIds: string[]): Promise<{ items: unknown[] }> {
  return request<{ items: unknown[] }>('POST', '/room-lease-status', { spatial_node_ids: nodeIds });
}
