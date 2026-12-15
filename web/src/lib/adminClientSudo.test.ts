import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { server } from '@/mocks/server';
import { adminDownload, adminPost, adminUpload } from './adminClient';
import { clearToken, setToken } from './authToken';
import { setCurrentOrgId } from './orgContext';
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
    clearToken();
    setCurrentOrgId(null);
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

  it('A 触发 sudo 后切到 B 时不重放 A 的请求', async () => {
    let calls = 0;
    server.use(
      http.post(`${base}/test/sudo-switch-account`, () => {
        calls += 1;
        return sudoRequired();
      }),
    );
    let approvalRequested = false;
    let approve: (approved: boolean) => void = () => undefined;
    const unregister = registerSudoApprovalHandler(() => {
      approvalRequested = true;
      return new Promise<boolean>((resolve) => {
        approve = resolve;
      });
    });

    setToken('token-a');
    const pending = adminPost('/test/sudo-switch-account', { value: 1 }).catch((cause: unknown) => cause);
    await vi.waitFor(() => expect(approvalRequested).toBe(true));
    setToken('token-b');
    approve(true);
    const error = await pending;

    expect(calls).toBe(1);
    expect(error).toMatchObject({ code: 'SUDO_REQUIRED' });
    unregister();
  });

  it('sudo 验证期间切换组织时不重放原请求', async () => {
    let calls = 0;
    server.use(
      http.post(`${base}/test/sudo-switch-org`, () => {
        calls += 1;
        return sudoRequired();
      }),
    );
    let approvalRequested = false;
    let approve: (approved: boolean) => void = () => undefined;
    const unregister = registerSudoApprovalHandler(() => {
      approvalRequested = true;
      return new Promise<boolean>((resolve) => {
        approve = resolve;
      });
    });

    setToken('token-a');
    setCurrentOrgId('org-a');
    const pending = adminPost('/test/sudo-switch-org', { value: 1 }).catch((cause: unknown) => cause);
    await vi.waitFor(() => expect(approvalRequested).toBe(true));
    setCurrentOrgId('org-b');
    setCurrentOrgId('org-a');
    approve(true);
    const error = await pending;

    expect(calls).toBe(1);
    expect(error).toMatchObject({ code: 'SUDO_REQUIRED' });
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

  it('上传分支验证通过后带同一个幂等键重放原请求', async () => {
    let calls = 0;
    const idempotencyKeys: Array<string | null> = [];
    server.use(
      http.post(`${base}/test/upload-sudo-retry`, ({ request }) => {
        calls += 1;
        idempotencyKeys.push(request.headers.get('idempotency-key'));
        return calls === 1 ? sudoRequired() : ok({ uploaded: true });
      }),
    );
    const unregister = registerSudoApprovalHandler(() => Promise.resolve(true));

    await expect(adminUpload<{ uploaded: boolean }>('/test/upload-sudo-retry', new FormData()))
      .resolves.toEqual({ uploaded: true });

    expect(calls).toBe(2);
    expect(idempotencyKeys[0]).not.toBeNull();
    expect(idempotencyKeys[1]).toBe(idempotencyKeys[0]);
    unregister();
  });

  it('上传分支 sudo 验证期间会话代数前进时不重放原请求', async () => {
    let calls = 0;
    server.use(
      http.post(`${base}/test/upload-sudo-epoch`, () => {
        calls += 1;
        return sudoRequired();
      }),
    );
    let approvalRequested = false;
    let approve: (approved: boolean) => void = () => undefined;
    const unregister = registerSudoApprovalHandler(() => {
      approvalRequested = true;
      return new Promise<boolean>((resolve) => {
        approve = resolve;
      });
    });

    setToken('token-a');
    const pending = adminUpload('/test/upload-sudo-epoch', new FormData()).catch((cause: unknown) => cause);
    await vi.waitFor(() => expect(approvalRequested).toBe(true));
    setToken('token-a');
    approve(true);
    const error = await pending;

    expect(calls).toBe(1);
    expect(error).toMatchObject({ code: 'SUDO_REQUIRED' });
    unregister();
  });

  it('下载分支验证通过后重放原请求并返回文件', async () => {
    let calls = 0;
    server.use(
      http.get(`${base}/test/download-sudo-retry`, () => {
        calls += 1;
        return calls === 1
          ? sudoRequired()
          : new HttpResponse('file-body', {
              headers: {
                'content-type': 'application/octet-stream',
                'content-disposition': 'attachment; filename="result.bin"',
              },
            });
      }),
    );
    const unregister = registerSudoApprovalHandler(() => Promise.resolve(true));

    const file = await adminDownload('/test/download-sudo-retry');

    expect(calls).toBe(2);
    expect(file.fileName).toBe('result.bin');
    expect(await file.blob.text()).toBe('file-body');
    unregister();
  });

  it('下载分支 sudo 验证期间会话代数前进时不重放原请求', async () => {
    let calls = 0;
    server.use(
      http.get(`${base}/test/download-sudo-epoch`, () => {
        calls += 1;
        return sudoRequired();
      }),
    );
    let approvalRequested = false;
    let approve: (approved: boolean) => void = () => undefined;
    const unregister = registerSudoApprovalHandler(() => {
      approvalRequested = true;
      return new Promise<boolean>((resolve) => {
        approve = resolve;
      });
    });

    setToken('token-a');
    const pending = adminDownload('/test/download-sudo-epoch').catch((cause: unknown) => cause);
    await vi.waitFor(() => expect(approvalRequested).toBe(true));
    setToken('token-a');
    approve(true);
    const error = await pending;

    expect(calls).toBe(1);
    expect(error).toMatchObject({ code: 'SUDO_REQUIRED' });
    unregister();
  });
});
