import { expect, type Page } from '@playwright/test';

import { apiFetch } from './browser';
import { expectLifecycleRecord, expectOkEnvelope, sha256Hex } from './contracts';
import { adminAccount } from './env';

export type SudoOperation = 'plugin_install' | 'plugin_upgrade' | 'plugin_enable' | 'plugin_disable' | 'plugin_uninstall';

export async function createSudoToken(page: Page, operation: SudoOperation, pluginCode: string): Promise<string> {
  const requestHash = sha256Hex(`${operation}:${pluginCode}`);
  const challenge = await apiFetch(page, '/api/admin/v1/security/sudo/challenges', {
    method: 'POST',
    body: {
      operation,
      plugin_code: pluginCode,
      request_hash: requestHash,
    },
  });
  expect(challenge.status, '发起二次验证挑战必须成功').toBe(200);
  const challengePayload = expectOkEnvelope(challenge.body);
  expect(typeof challengePayload.challenge_id, '挑战必须带 challenge_id').toBe('string');
  expect(challengePayload.methods, '挑战必须声明 password 或 totp').toEqual(expect.arrayContaining(['password']));

  const verified = await apiFetch(page, '/api/admin/v1/security/sudo/verify', {
    method: 'POST',
    body: {
      challenge_id: challengePayload.challenge_id,
      method: 'password',
      credential: adminAccount.password,
    },
  });
  expect(verified.status, '二次验证必须成功').toBe(200);
  const approval = expectOkEnvelope(verified.body);
  expect(typeof approval.sudo_token, '二次验证必须签发一次性 sudo_token').toBe('string');
  expect(approval.operation).toBe(operation);
  expect(approval.plugin_code).toBe(pluginCode);
  expect(approval.request_hash).toBe(requestHash);
  expect(approval.consumed_at).toBeNull();
  return String(approval.sudo_token);
}

export async function pollLifecycleUntilDone(page: Page, requestId: string): Promise<Record<string, unknown>> {
  let last: Record<string, unknown> | null = null;
  await expect
    .poll(
      async () => {
        const response = await apiFetch(page, `/api/admin/v1/lifecycle-requests/${encodeURIComponent(requestId)}`);
        expect(response.status, '生命周期详情必须可读').toBe(200);
        last = expectOkEnvelope(response.body);
        expectLifecycleRecord(last);
        return String(last.status);
      },
      { timeout: 10_000, intervals: [100, 200, 500] },
    )
    .toMatch(/^(succeeded|failed|cancelled)$/);
  expect(last, '生命周期轮询必须有结果').not.toBeNull();
  return last as unknown as Record<string, unknown>;
}
