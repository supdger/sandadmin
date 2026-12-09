import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { http, HttpResponse } from 'msw';
import { describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { server } from '@/mocks/server';
import { MfaEnrollmentModal } from './MfaEnrollmentModal';

const base = `${env.apiBaseUrl}/admin/v1`;

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'req-ok' });
}

describe('MfaEnrollmentModal', () => {
  it('展示 MFA_CODE_INVALID 服务端错误，改正后显示一次性恢复码', async () => {
    let confirmCalls = 0;
    const secret = Array.from(crypto.getRandomValues(new Uint8Array(32)), (byte) => 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'[byte % 32]).join('');
    const recoveryCodes = [`rc-${crypto.randomUUID()}`, `rc-${crypto.randomUUID()}`];
    server.use(
      http.post(`${base}/me/mfa/enrollments`, () =>
        ok({
          secret,
          otpauth_url: `otpauth://totp/SandAdmin:admin?secret=${secret}&issuer=SandAdmin`,
        }),
      ),
      http.post(`${base}/me/mfa/enrollments/confirm`, () => {
        confirmCalls += 1;
        return confirmCalls === 1
          ? HttpResponse.json(
              {
                code: 'MFA_CODE_INVALID',
                message: '验证码不正确或已经过期',
                fields: { code: ['验证码不正确或已经过期'] },
                request_id: 'req-mfa-error',
              },
              { status: 422 },
            )
          : ok({ enabled: true, recovery_codes: recoveryCodes });
      }),
    );
    const onEnabled = vi.fn();
    render(<MfaEnrollmentModal visible onClose={() => undefined} onEnabled={onEnabled} />);

    const input = await screen.findByPlaceholderText('请输入 6 位验证码');
    await userEvent.type(input, '000000');
    await userEvent.click(screen.getByRole('button', { name: '确认绑定' }));
    expect(await screen.findByText('验证码不正确或已经过期')).toBeInTheDocument();
    expect(onEnabled).not.toHaveBeenCalled();

    await userEvent.clear(input);
    await userEvent.type(input, '123456');
    await userEvent.click(screen.getByRole('button', { name: '确认绑定' }));

    expect(await screen.findByText(recoveryCodes[0])).toBeInTheDocument();
    expect(screen.getByText('恢复码只显示这一次。验证器不可用时可以代替动态验证码，请离线妥善保存。')).toBeInTheDocument();
    expect(onEnabled).toHaveBeenCalledTimes(1);
    expect(confirmCalls).toBe(2);
  });
});
