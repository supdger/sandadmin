import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import { server } from '@/mocks/server';
import { adminPost } from './adminClient';
import { registerSudoApprovalHandler, resetSudoApproval } from './sudoFlow';

const base = `${env.apiBaseUrl}/admin/v1`;

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'req-ok' });
}

function sudoRequired() {
  return HttpResponse.json(
    { code: 'SUDO_REQUIRED', message: '需要再次验证后才能继续', request_id: 'req-sudo' },
    { status: 403 },
  );
}

describe('adminClient sudo 自动续发', () => {
  afterEach(() => {
    resetSudoApproval();
  });

  it('验证通过后带同一个幂等键重放原请求', async () => {
    let calls = 0;
    const idempotencyKeys: Array<string | null> = [];
    server.use(
      http.post(`${base}/test/sudo-retry`, ({ request }) => {
        calls += 1;
        idempotencyKeys.push(request.headers.get('idempotency-key'));
        return calls === 1 ? sudoRequired() : ok({ done: true });
      }),
    );
    const unregister = registerSudoApprovalHandler(() => Promise.resolve(true));

    await expect(adminPost<{ done: boolean }>('/test/sudo-retry', { value: 1 })).resolves.toEqual({ done: true });

    expect(calls).toBe(2);
    expect(idempotencyKeys[0]).not.toBeNull();
    expect(idempotencyKeys[1]).toBe(idempotencyKeys[0]);
    unregister();
  });

  it('用户取消验证时不重放，原错误继续抛给调用方', async () => {
    let calls = 0;
    server.use(
      http.post(`${base}/test/sudo-cancel`, () => {
        calls += 1;
        return sudoRequired();
      }),
    );
    const unregister = registerSudoApprovalHandler(() => Promise.resolve(false));

    const error = await adminPost('/test/sudo-cancel', {}).catch((cause: unknown) => cause);

    expect(calls).toBe(1);
    expect(error).toMatchObject({ code: 'SUDO_REQUIRED' });
    unregister();
  });
});
