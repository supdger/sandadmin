import { createHash } from 'node:crypto';

import { expect } from '@playwright/test';

export interface Envelope {
  code?: unknown;
  message?: unknown;
  data?: unknown;
  request_id?: unknown;
}

export function asEnvelope(body: unknown): Envelope {
  expect(body, '响应必须是 JSON 对象').toBeTruthy();
  expect(typeof body, '响应必须是 JSON 对象').toBe('object');
  return body as Envelope;
}

export function expectOkEnvelope(body: unknown): Record<string, unknown> {
  const envelope = asEnvelope(body);
  expect(envelope.code, 'v1 成功响应码必须是 OK').toBe('OK');
  expect(typeof envelope.request_id, '响应必须带 request_id').toBe('string');
  expect(envelope.data, '成功响应必须带 data').toBeTruthy();
  expect(typeof envelope.data, 'data 必须是对象').toBe('object');
  return envelope.data as Record<string, unknown>;
}

export function expectErrorEnvelope(body: unknown, code: string): Envelope {
  const envelope = asEnvelope(body);
  expect(envelope.code, `错误码必须是 ${code}`).toBe(code);
  expect(typeof envelope.message, '错误必须带给人看的说明').toBe('string');
  expect(String(envelope.message).length, '错误说明不能为空').toBeGreaterThan(0);
  expect(typeof envelope.request_id, '错误响应必须带 request_id').toBe('string');
  return envelope;
}

export function expectRuntimeManifest(data: Record<string, unknown>): void {
  expect(typeof data.assembly_release_id, '运行清单必须有装配代次').toBe('string');
  expect(String(data.assembly_sha256), '装配摘要必须是 sha256').toMatch(/^[a-f0-9]{64}$/);
  expect(typeof data.state_version, '运行清单必须有插件状态版本').toBe('number');
  expect(typeof data.authz_version, '运行清单必须有权限版本').toBe('number');
  expect(Array.isArray(data.plugins), '运行清单必须有插件数组').toBe(true);
  for (const plugin of (data.plugins ?? []) as Array<Record<string, unknown>>) {
    expect(String(plugin.app), '插件标识必须符合 N00 命名规则').toMatch(/^[a-z0-9]+(-[a-z0-9]+)*$/);
    expect(['installing', 'disabled', 'enabled', 'upgrading', 'uninstalling', 'uninstalled', 'broken']).toContain(plugin.state);
    expect(['ready', 'draining', 'blocked', 'files_missing', 'assembly_mismatch', 'recovery_required']).toContain(plugin.derived_state);
    expect(String(plugin.route_prefix), '插件后端前缀必须符合 N00 规则').toMatch(/^\/api\/admin\/v1\/plugin\/[a-z0-9]+(-[a-z0-9]+)*\/$/);
    expect(String(plugin.frontend_route_prefix), '插件前端前缀必须符合 N00 规则').toMatch(/^\/plugin\/[a-z0-9]+(-[a-z0-9]+)*\/$/);
    expect(Array.isArray(plugin.menu_keys), '插件必须声明菜单键数组').toBe(true);
    expect(Array.isArray(plugin.extension_slots), '插件必须声明扩展槽数组').toBe(true);
  }
}

export function expectLifecycleRecord(data: Record<string, unknown>, kind?: string): void {
  expect(typeof data.request_id, '生命周期单必须有 request_id').toBe('string');
  expect(String(data.request_hash), '生命周期单必须有 sha256 请求摘要').toMatch(/^[a-f0-9]{64}$/);
  if (kind) {
    expect(data.kind, '生命周期动作必须正确').toBe(kind);
  }
  expect(['install', 'upgrade', 'enable', 'disable', 'uninstall', 'recover', 'purge_offline']).toContain(data.kind);
  expect(['queued', 'running', 'succeeded', 'failed', 'recovering', 'cancelled']).toContain(data.status);
  expect(['user', 'cli', 'deployment']).toContain(data.actor_type);
  expect(typeof data.recovery_required, '生命周期单必须标注是否需要恢复').toBe('boolean');
}

export function sha256Hex(input: string): string {
  return createHash('sha256').update(input).digest('hex');
}
