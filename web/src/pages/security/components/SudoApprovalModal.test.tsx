import type { ReactNode } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it } from 'vitest';

import { env } from '@/config/env';
import { server } from '@/mocks/server';
import { MOCK_PASSWORD } from '@/mocks/handlers/auth';
import { adminPost } from '@/lib/adminClient';
import { resetSudoApproval } from '@/lib/sudoFlow';
import { SudoApprovalModal } from './SudoApprovalModal';

const base = `${env.apiBaseUrl}/admin/v1`;

function wrap({ children }: { children: ReactNode }) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return <QueryClientProvider client={client}>{children}</QueryClientProvider>;
}

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'req-ok' });
}

describe('SudoApprovalModal', () => {
  afterEach(() => {
    resetSudoApproval();
  });

  it('输入密码和 MFA 码验证成功后自动续发原请求', async () => {
    let protectedCalls = 0;
    const sudoBodies: Array<{ password?: string; code?: string }> = [];
    server.use(
      http.get(`${base}/me/mfa`, () =>
        ok({
          enabled: true,
          required: false,
          required_reason: null,
          pending_enrollment: false,
          recovery_codes_left: 7,
          must_enroll_mfa: false,
          available_methods: ['totp', 'recovery_code'],
        }),
      ),
      http.post(`${base}/auth/sudo`, async ({ request }) => {
        sudoBodies.push((await request.json()) as { password?: string; code?: string });
        return ok({ sudo_until_time: '2026-01-01T00:10:00Z', sudo_scope: 'sudo' });
      }),
      http.post(`${base}/test/protected`, () => {
        protectedCalls += 1;
        return protectedCalls === 1
          ? HttpResponse.json(
              { code: 'SUDO_REQUIRED', message: '需要再次验证后才能继续', request_id: 'req-sudo' },
              { status: 403 },
            )
          : ok({ saved: true });
      }),
    );

    render(<SudoApprovalModal />, { wrapper: wrap });
    const originalRequest = adminPost<{ saved: boolean }>('/test/protected', { name: 'x' });
    void originalRequest.catch(() => undefined);

    expect(await screen.findByText('请再次验证身份')).toBeInTheDocument();
    await userEvent.type(await screen.findByPlaceholderText('请输入当前密码'), MOCK_PASSWORD);
    await userEvent.type(await screen.findByPlaceholderText('输入验证器验证码或恢复码'), '123456');
    await userEvent.click(screen.getByRole('button', { name: '继续验证' }));

    await expect(originalRequest).resolves.toEqual({ saved: true });
    expect(protectedCalls).toBe(2);
    expect(sudoBodies).toEqual([{ password: MOCK_PASSWORD, code: '123456' }]);
  });
});
