import '@douyinfe/semi-ui/react19-adapter';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { env } from '@/config/env';
import { adminPost, adminUpload } from '@/lib/adminClient';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { SudoApprovalModal } from './SudoApprovalModal';

const base = `${env.apiBaseUrl}/admin/v1`;

function renderModal() {
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  render(
    <QueryClientProvider client={queryClient}>
      <SudoApprovalModal />
    </QueryClientProvider>,
  );
}

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'req-ok' });
}

describe('SudoApprovalModal', () => {
  afterEach(() => {
    clearToken();
  });

  it('verifies the password and lets adminClient replay the original request', async () => {
    setToken('mock-admin-token');
    renderModal();
    let calls = 0;
    const idempotencyKeys: Array<string | null> = [];
    server.use(
      http.post(`${base}/test/protected-write`, ({ request }) => {
        calls += 1;
        idempotencyKeys.push(request.headers.get('idempotency-key'));
        if (calls === 1) {
          return HttpResponse.json(
            { code: 'SUDO_REQUIRED', message: '需要再次验证后才能继续', request_id: 'req-sudo' },
            { status: 403 },
          );
        }
        return ok({ done: true });
      }),
    );

    const promise = adminPost<{ done: boolean }>('/test/protected-write', { name: 'x' });

    expect(await screen.findByText('请再验证一次')).toBeInTheDocument();
    await userEvent.type(await screen.findByPlaceholderText('请输入当前密码'), 'Admin@123456');
    await userEvent.click(screen.getByRole('button', { name: '验证并继续' }));

    await expect(promise).resolves.toEqual({ done: true });
    expect(calls).toBe(2);
    expect(idempotencyKeys[0]).not.toBeNull();
    expect(idempotencyKeys[1]).toBe(idempotencyKeys[0]);
  });


  it('replays an upload with the same Idempotency-Key after approval', async () => {
    setToken('mock-admin-token');
    renderModal();
    let calls = 0;
    const idempotencyKeys: Array<string | null> = [];
    server.use(
      http.post(`${base}/test/protected-upload`, ({ request }) => {
        calls += 1;
        idempotencyKeys.push(request.headers.get('idempotency-key'));
        if (calls === 1) {
          return HttpResponse.json(
            { code: 'SUDO_REQUIRED', message: '需要再次验证后才能继续', request_id: 'req-sudo' },
            { status: 403 },
          );
        }
        return ok({ uploaded: true });
      }),
    );
    const form = new FormData();

    const promise = adminUpload<{ uploaded: boolean }>('/test/protected-upload', form);

    expect(await screen.findByText('请再验证一次')).toBeInTheDocument();
    await userEvent.type(await screen.findByPlaceholderText('请输入当前密码'), 'Admin@123456');
    await userEvent.click(screen.getByRole('button', { name: '验证并继续' }));

    await expect(promise).resolves.toEqual({ uploaded: true });
    expect(calls).toBe(2);
    expect(idempotencyKeys[0]).not.toBeNull();
    expect(idempotencyKeys[1]).toBe(idempotencyKeys[0]);
  });

  it('shows the server verification failure and keeps the dialog open', async () => {
    setToken('mock-admin-token');
    renderModal();
    server.use(
      http.post(`${base}/test/protected-write`, () =>
        HttpResponse.json(
          { code: 'SUDO_REQUIRED', message: '需要再次验证后才能继续', request_id: 'req-sudo' },
          { status: 403 },
        ),
      ),
    );

    void adminPost('/test/protected-write', {}).catch(() => undefined);
    expect(await screen.findByText('请再验证一次')).toBeInTheDocument();
    await userEvent.type(await screen.findByPlaceholderText('请输入当前密码'), 'wrong-password');
    await userEvent.click(screen.getByRole('button', { name: '验证并继续' }));

    expect(await screen.findByText('再验证没有通过，请重新输入')).toBeInTheDocument();
    expect(screen.getByText('请再验证一次')).toBeInTheDocument();
  });
});
