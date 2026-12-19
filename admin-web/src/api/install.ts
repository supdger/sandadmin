import { z } from 'zod';

import { env } from '@/config/env';
import i18n from '@/i18n/i18n';
import { AdminApiError } from '@/lib/adminClient';

/** 首次安装接口不走 /api/admin/v1；未安装时后台还没有会话、权限和 v1 依赖。 */

const envItemSchema = z.object({
  key: z.string(),
  name: z.string(),
  ok: z.boolean(),
  detail: z.string(),
});

const statusSchema = z.object({
  installed: z.boolean(),
  lock_exists: z.boolean(),
  admin_exists: z.boolean().nullable(),
});

const envCheckSchema = z.object({
  passed: z.boolean(),
  items: z.array(envItemSchema),
});

const testDbSchema = z.object({
  ok: z.boolean(),
  driver: z.string(),
  server_version: z.string(),
  message: z.string(),
});

const installResultSchema = z.object({
  installed: z.boolean(),
  admin_user_id: z.number(),
  reload_signaled: z.boolean(),
  message: z.string(),
});

export type InstallStatus = z.infer<typeof statusSchema>;
export type EnvCheckResult = z.infer<typeof envCheckSchema>;
export type TestDbResult = z.infer<typeof testDbSchema>;
export type InstallResult = z.infer<typeof installResultSchema>;

export interface DatabaseInput {
  db_type: 'pgsql' | 'mysql';
  db_host: string;
  db_port: string;
  db_name: string;
  db_user: string;
  db_password: string;
  db_tls_mode?: '' | 'verify-full' | 'disable';
  db_tls_ca?: string;
  db_tls_cert?: string;
  db_tls_key?: string;
}

export interface InstallInput extends DatabaseInput {
  admin_username: string;
  admin_phone: string;
  admin_nickname: string;
  admin_password: string;
}

interface SuccessEnvelope {
  code?: string;
  data?: unknown;
  request_id?: string;
}

interface ErrorEnvelope {
  code?: string;
  message?: string;
  fields?: Record<string, string[]>;
  request_id?: string;
}

function setupUrl(path: string): string {
  const base = env.apiBaseUrl.replace(/\/+$/, '');
  return `${base}/setup${path}`;
}

function systemError(init: {
  code?: string;
  requestId?: string;
  method: string;
  url: string;
  httpStatus: number;
  message?: string;
}): AdminApiError {
  const network = init.code === 'NETWORK_ERROR';
  const backendMessage = init.message?.trim();
  return new AdminApiError({
    code: init.code ?? 'INTERNAL_ERROR',
    message:
      network || !backendMessage
        ? i18n.t(network ? 'errors.network.message' : 'errors.system.message')
        : backendMessage,
    httpStatus: init.httpStatus,
    requestId: init.requestId,
    method: init.method,
    url: init.url,
    system: true,
  });
}

async function request<T>(
  method: 'GET' | 'POST',
  path: string,
  body: unknown,
  schema: z.ZodType<T>,
  setupToken?: string,
): Promise<T> {
  const url = setupUrl(path);
  const headers: Record<string, string> = {
    Accept: 'application/json',
    [env.csrfHeaderName]: env.csrfHeaderValue,
  };
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }
  if (setupToken !== undefined && setupToken.trim() !== '') {
    headers['X-Setup-Token'] = setupToken.trim();
  }

  let res: Response;
  try {
    res = await fetch(url, {
      method,
      headers,
      credentials: 'include',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw systemError({ code: 'NETWORK_ERROR', method, url, httpStatus: 0 });
  }

  const headerRequestId = res.headers.get('x-request-id') ?? undefined;
  let payload: unknown = null;
  try {
    payload = await res.json();
  } catch {
    payload = null;
  }

  if (!res.ok) {
    const errorPayload = (payload ?? {}) as ErrorEnvelope;
    const requestId = errorPayload.request_id ?? headerRequestId;
    if (res.status >= 500 || typeof errorPayload.code !== 'string') {
      throw systemError({
        code: typeof errorPayload.code === 'string' ? errorPayload.code : undefined,
        requestId,
        method,
        url,
        httpStatus: res.status,
        message: typeof errorPayload.message === 'string' ? errorPayload.message : undefined,
      });
    }
    throw new AdminApiError({
      code: errorPayload.code,
      message: errorPayload.message || i18n.t('errors.system.message'),
      fields: errorPayload.fields,
      httpStatus: res.status,
      requestId,
      method,
      url,
      system: false,
    });
  }

  const success = payload as SuccessEnvelope | null;
  if (!success || success.code !== 'OK') {
    throw systemError({ requestId: success?.request_id ?? headerRequestId, method, url, httpStatus: res.status });
  }
  try {
    return schema.parse(success.data);
  } catch {
    throw systemError({ requestId: success.request_id ?? headerRequestId, method, url, httpStatus: res.status });
  }
}

export function getInstallStatus(): Promise<InstallStatus> {
  return request('GET', '/status', undefined, statusSchema);
}

export function getEnvironmentCheck(): Promise<EnvCheckResult> {
  return request('GET', '/env-check', undefined, envCheckSchema);
}

export function testDatabase(input: DatabaseInput, setupToken: string): Promise<TestDbResult> {
  return request('POST', '/test-db', input, testDbSchema, setupToken);
}

export function installSystem(input: InstallInput, setupToken: string): Promise<InstallResult> {
  return request('POST', '/install', input, installResultSchema, setupToken);
}
