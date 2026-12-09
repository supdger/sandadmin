import type { HttpHandler } from 'msw';
import { http } from 'msw';

import { failV1, okV1, requireUser, v1Base } from './_v1';

let mfaEnabled = false;
let lastSudoTime = 0;

function mfaStatus() {
  return {
    enabled: mfaEnabled,
    required: false,
    required_reason: null,
    pending_enrollment: false,
    recovery_codes_left: mfaEnabled ? 8 : 0,
    must_enroll_mfa: false,
    available_methods: ['totp', 'recovery_code'],
  };
}

function recoveryCodes(): string[] {
  return Array.from({ length: 8 }, (_, index) => `test-recovery-${index + 1}`);
}

/** 安全域开发桩：MFA、sudo、口令策略与找回密码。 */
export default [
  http.get(`${v1Base}/me/mfa`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    return okV1(mfaStatus());
  }),

  http.post(`${v1Base}/me/mfa/enrollments`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    if (mfaEnabled) {
      return failV1(409, 'MFA_ALREADY_ENABLED', '双因素已经开启，请先重置后再绑定');
    }
    return okV1({
      secret: 'JBSWY3DPEHPK3PXP',
      otpauth_url: 'otpauth://totp/SandAdmin:admin?secret=JBSWY3DPEHPK3PXP&issuer=SandAdmin',
    });
  }),

  http.post(`${v1Base}/me/mfa/enrollments/confirm`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as { code?: string };
    if (body.code !== '123456') {
      return failV1(422, 'MFA_CODE_INVALID', '验证码不正确或已经过期', { code: ['验证码不正确或已经过期'] });
    }
    mfaEnabled = true;
    return okV1({ enabled: true, recovery_codes: recoveryCodes() });
  }),

  http.post(`${v1Base}/me/mfa/recovery-codes`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    if (!mfaEnabled) {
      return failV1(409, 'MFA_NOT_ENABLED', '双因素还没有开启');
    }
    if (Date.now() - lastSudoTime > 10 * 60 * 1000) {
      return failV1(403, 'SUDO_REQUIRED', '需要再次验证后才能继续');
    }
    return okV1({ recovery_codes: recoveryCodes() });
  }),

  http.delete(`${v1Base}/me/mfa`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    if (Date.now() - lastSudoTime > 10 * 60 * 1000) {
      return failV1(403, 'SUDO_REQUIRED', '需要再次验证后才能继续');
    }
    mfaEnabled = false;
    return okV1({});
  }),

  http.post(`${v1Base}/auth/sudo`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as { password?: string; code?: string };
    if (body.password !== 'Admin@123456') {
      return failV1(422, 'SUDO_VERIFICATION_FAILED', '密码不对，请再试一遍');
    }
    if (mfaEnabled && body.code !== '123456' && !body.code?.startsWith('test-recovery-')) {
      return failV1(422, 'MFA_CODE_INVALID', '验证码不正确或已经过期', { code: ['验证码不正确或已经过期'] });
    }
    lastSudoTime = Date.now();
    return okV1({ sudo_until_time: new Date(lastSudoTime + 10 * 60 * 1000).toISOString(), sudo_scope: 'sudo' });
  }),

  http.get(`${v1Base}/auth/recovery/capability`, () => okV1({ available: true, channels: ['sms', 'email'] })),

  http.post(`${v1Base}/auth/recovery/email-links`, () =>
    okV1({ sent: true, channel: 'email', message: '如果该账号可以使用邮箱找回密码，重置邮件已经发出。请按邮件提示继续。' }),
  ),

  http.post(`${v1Base}/auth/recovery/sms-codes`, () =>
    okV1({ sent: true, channel: 'sms', message: '如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。' }),
  ),

  http.post(`${v1Base}/auth/recovery/verifications`, async ({ request }) => {
    const body = (await request.json()) as { token?: string; account?: string; code?: string };
    if (body.token === 'valid-token') {
      return okV1({ valid: true, channel: 'email' });
    }
    if (body.code === '123456' && body.account) {
      return okV1({ valid: true, channel: 'sms', ticket: 'valid-ticket' });
    }
    return failV1(422, 'RECOVERY_TOKEN_INVALID', '找回凭据无效或已经过期，请重新申请');
  }),

  http.post(`${v1Base}/auth/recovery/password`, async ({ request }) => {
    const body = (await request.json()) as { token?: string; new_password?: string };
    if (body.token !== 'valid-token' && body.token !== 'valid-ticket') {
      return failV1(422, 'RECOVERY_TOKEN_INVALID', '找回凭据无效或已经过期，请重新申请');
    }
    if (!body.new_password || body.new_password.length < 8) {
      return failV1(422, 'VALIDATION_FAILED', '密码太短了', { new_password: ['密码太短了，至少要 8 位'] });
    }
    return okV1({ reset: true });
  }),
] satisfies HttpHandler[];
