import type { HttpHandler } from 'msw';
import { http } from 'msw';

import { failV1, okV1, requireUser, v1Base } from './_v1';

const VALID_TOTP = '123456';
const SECRET = 'JBSWY3DPEHPK3PXP';

interface SecurityState {
  enabled: boolean;
  pending: boolean;
  recoveryCodes: string[];
}

const initialState = (): SecurityState => ({
  enabled: false,
  pending: false,
  recoveryCodes: [],
});

let state = initialState();

function makeRecoveryCodes(prefix: string): string[] {
  return Array.from({ length: 10 }, (_, index) => {
    const compact = `${prefix}${index}ABCDEFGHJKLM`.slice(0, 16);
    return compact.replace(/(.{4})(?=.)/g, '$1-');
  });
}

function validSecondFactor(code: string): 'totp' | 'recovery' | null {
  if (code === VALID_TOTP) {
    return 'totp';
  }
  if (state.recoveryCodes.includes(code)) {
    return 'recovery';
  }
  return null;
}

async function bodyCode(request: Request): Promise<string> {
  try {
    const body = (await request.json()) as { code?: unknown };
    return typeof body.code === 'string' ? body.code.trim() : '';
  } catch {
    return '';
  }
}

export const __securityMock = {
  reset() {
    state = initialState();
  },
  enable() {
    state.enabled = true;
    state.recoveryCodes = makeRecoveryCodes('AAAA');
  },
};

export default [
  http.get(`${v1Base}/me/mfa`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const required = auth.user.is_admin === true;
    return okV1({
      enabled: state.enabled,
      required,
      required_reason: required ? 'admin' : null,
      pending_enrollment: state.pending,
      recovery_codes_left: state.recoveryCodes.length,
      must_enroll_mfa: required && !state.enabled,
      available_methods: state.enabled ? ['totp', 'recovery_code'] : [],
    });
  }),

  http.post(`${v1Base}/me/mfa/enrollments`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    if (state.enabled) {
      return failV1(409, 'MFA_ALREADY_ENABLED', '双因素已经开启，请先重置后再绑定');
    }
    state.pending = true;
    return okV1({
      secret: SECRET,
      otpauth_url: `otpauth://totp/SandAdmin:${encodeURIComponent(auth.user.username)}?secret=${SECRET}&issuer=SandAdmin`,
    });
  }),

  http.post(`${v1Base}/me/mfa/enrollments/confirm`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const code = await bodyCode(request);
    if (code !== VALID_TOTP) {
      return failV1(422, 'MFA_CODE_INVALID', '验证码不正确或已经过期', {
        code: ['验证码不正确或已经过期'],
      });
    }
    state.enabled = true;
    state.pending = false;
    state.recoveryCodes = makeRecoveryCodes('BBBB');
    return okV1({ enabled: true, recovery_codes: state.recoveryCodes });
  }),

  http.post(`${v1Base}/me/mfa/recovery-codes`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    if (!state.enabled) {
      return failV1(409, 'MFA_NOT_ENABLED', '双因素还没有开启');
    }
    state.recoveryCodes = makeRecoveryCodes(`CCCC`);
    return okV1({ recovery_codes: state.recoveryCodes });
  }),

  http.delete(`${v1Base}/me/mfa`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    if (!state.enabled) {
      return failV1(409, 'MFA_NOT_ENABLED', '双因素还没有开启');
    }
    if (auth.user.is_admin === true) {
      return failV1(403, 'MFA_REQUIRED', '当前账号按安全策略必须开启双因素');
    }
    state.enabled = false;
    state.pending = false;
    state.recoveryCodes = [];
    return okV1({ disabled: true });
  }),

  http.post(`${v1Base}/auth/sudo`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    let body: { password?: unknown; code?: unknown } = {};
    try {
      body = (await request.json()) as typeof body;
    } catch {
      body = {};
    }
    const password = typeof body.password === 'string' ? body.password : '';
    if (password === '' || password !== auth.user.password) {
      return failV1(403, 'SUDO_VERIFICATION_FAILED', '再验证没有通过，请重新输入');
    }
    if (state.enabled) {
      const code = typeof body.code === 'string' ? body.code.trim() : '';
      const kind = validSecondFactor(code);
      if (kind === null) {
        return failV1(403, 'SUDO_VERIFICATION_FAILED', '再验证没有通过，请重新输入');
      }
      if (kind === 'recovery') {
        state.recoveryCodes = state.recoveryCodes.filter((item) => item !== code);
      }
    }
    return okV1({ sudo_until_time: '2099-01-01 00:10:00' });
  }),
] satisfies HttpHandler[];
