import { env } from '@/config/env';

export interface PortalUser {
  id: string;
  tenant_code: string;
  login_name: string;
  display_name: string;
  email: string | null;
  phone: string | null;
  state: string;
}

export interface PortalSession {
  id: string;
  is_current: boolean;
  auth_time: string;
  last_seen_time: string | null;
  expire_time: string;
}

export interface AuthorizedApp {
  id: string;
  application_id: string;
  client_id: string;
  name: string;
  scope: string;
  create_time: string;
  update_time: string;
}

export interface SecurityCenterResult {
  user: PortalUser;
  sessions: PortalSession[];
  authorized_apps: AuthorizedApp[];
}

export interface ConsentStatus {
  client_id: string;
  name: string;
  scopes: string[];
  consent_required: boolean;
}

export class PortalApiError extends Error {
  readonly code: string;
  readonly status: number;

  constructor(status: number, code: string, message: string) {
    super(message);
    this.name = 'PortalApiError';
    this.status = status;
    this.code = code;
  }
}

type PortalQuery = Record<string, string | null | undefined>;

function joinUrl(path: string, query?: PortalQuery): string {
  const base = env.apiBaseUrl.replace(/\/+$/, '');
  const url = `${base}/iam/v1${path}`;
  if (!query) {
    return url;
  }
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value !== null && value !== undefined && value !== '') {
      params.set(key, value);
    }
  }
  const suffix = params.toString();
  return suffix === '' ? url : `${url}?${suffix}`;
}

async function request<T>(
  method: string,
  path: string,
  body?: Record<string, unknown>,
  options?: { csrf?: boolean; query?: PortalQuery },
): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }
  if (options?.csrf === true) {
    headers['X-Sandiam-Portal'] = '1';
  }
  let response: Response;
  try {
    response = await fetch(joinUrl(path, options?.query), {
      method,
      headers,
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new PortalApiError(0, 'network_error', '网络连接失败，请稍后重试');
  }
  const text = await response.text();
  let parsed: unknown = null;
  if (text !== '') {
    try {
      parsed = JSON.parse(text) as unknown;
    } catch {
      throw new PortalApiError(response.status, 'response_format_invalid', '服务响应格式不正确，请稍后重试');
    }
  }
  if (!response.ok) {
    const failure = parsed as { error?: unknown; error_description?: unknown } | null;
    throw new PortalApiError(
      response.status,
      typeof failure?.error === 'string' ? failure.error : 'request_failed',
      typeof failure?.error_description === 'string' ? failure.error_description : '请求失败，请稍后重试',
    );
  }

  return parsed as T;
}

export function portalLogin(body: {
  tenant_code: string;
  login_name: string;
  password: string;
}): Promise<{ user: PortalUser; expires_in: number }> {
  return request('POST', '/auth/portal-login', body, { csrf: true });
}

export function portalLogout(): Promise<{ logged_out: boolean }> {
  return request('POST', '/auth/logout', {}, { csrf: true });
}

export function portalRegister(body: {
  tenant_code: string;
  login_name: string;
  password: string;
  display_name: string;
  email?: string;
  phone?: string;
}): Promise<{ user: PortalUser }> {
  return request('POST', '/users/register', body);
}

export function requestPasswordReset(body: {
  tenant_code: string;
  login_name: string;
}): Promise<{ accepted: boolean }> {
  return request('POST', '/auth/password-reset/request', body);
}

export function confirmPasswordReset(body: {
  tenant_code: string;
  login_name: string;
  reset_token: string;
  password: string;
}): Promise<{ reset: boolean }> {
  return request('POST', '/auth/password-reset/confirm', body);
}

export function securityCenter(): Promise<SecurityCenterResult> {
  return request('GET', '/users/me/security');
}

export function offlineSession(sessionId: string): Promise<{ offline: boolean }> {
  return request(
    'POST',
    `/users/me/sessions/${encodeURIComponent(sessionId)}/offline`,
    {},
    { csrf: true },
  );
}

export function revokeAuthorizedApp(consentId: string): Promise<{ revoked: boolean }> {
  return request(
    'POST',
    `/users/me/authorized-apps/${encodeURIComponent(consentId)}/revoke`,
    {},
    { csrf: true },
  );
}

export function consentStatus(query: PortalQuery): Promise<ConsentStatus> {
  return request('GET', '/oauth/consent', undefined, { query });
}

export function approveConsent(body: {
  client_id: string;
  scope: string;
  redirect_uri?: string;
  state?: string;
}): Promise<{ approved: boolean }> {
  return request('POST', '/oauth/consent', body, { csrf: true });
}

export function safePortalNext(next: string | null): string {
  if (
    next !== null
    && (next.startsWith('/portal/') || next.startsWith('/api/iam/v1/oauth/authorize'))
    && !next.startsWith('//')
  ) {
    return next;
  }

  return '/portal/security';
}
