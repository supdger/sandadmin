import type { HttpHandler } from 'msw';
import { http } from 'msw';

import { failV1, okV1, v1Base } from './_v1';

const UNIFORM_EMAIL_MESSAGE = '如果该账号可以使用邮箱找回密码，重置邮件已经发出。请按邮件提示继续。';
const UNIFORM_SMS_MESSAGE = '如果该账号可以使用短信找回密码，验证码已经发出。请按短信提示继续。';

export default [
  http.get(`${v1Base}/auth/recovery/capability`, () =>
    okV1({ available: true, channels: ['email'] }),
  ),

  http.post(`${v1Base}/auth/recovery/email-links`, () =>
    okV1({ sent: true, channel: 'email', message: UNIFORM_EMAIL_MESSAGE }),
  ),

  http.post(`${v1Base}/auth/recovery/sms-codes`, () =>
    okV1({ sent: true, channel: 'sms', message: UNIFORM_SMS_MESSAGE }),
  ),

  http.post(`${v1Base}/auth/recovery/verifications`, async ({ request }) => {
    const body = (await request.json()) as { token?: string; account?: string; code?: string };
    if (body.token !== undefined && body.token !== '') {
      if (!/^[0-9a-f]{64}$/.test(body.token)) {
        return failV1(422, 'RECOVERY_TOKEN_INVALID', '链接已失效，请重新申请', {
          token: ['链接已失效，请重新申请'],
        });
      }
      return okV1({ valid: true, channel: 'email' });
    }
    if (!/^[0-9]{6}$/.test(body.code ?? '') || !body.account) {
      return failV1(422, 'RECOVERY_TOKEN_INVALID', '验证码不对或已失效，请重新申请', {
        code: ['验证码不对或已失效，请重新申请'],
      });
    }
    return okV1({ valid: true, channel: 'sms', ticket: 'b'.repeat(64) });
  }),

  http.post(`${v1Base}/auth/recovery/password`, async ({ request }) => {
    const body = (await request.json()) as { token?: string; new_password?: string };
    if (!/^[0-9a-f]{64}$/.test(body.token ?? '')) {
      return failV1(422, 'RECOVERY_TOKEN_INVALID', '链接已失效，请重新申请', {
        token: ['链接已失效，请重新申请'],
      });
    }
    const password = body.new_password ?? '';
    if (!/[A-Za-z]/.test(password) || !/\d/.test(password) || password.length < 8) {
      return failV1(422, 'VALIDATION_FAILED', '密码里要有字母和数字', {
        new_password: ['密码里要有字母和数字'],
      });
    }
    return okV1({ reset: true });
  }),
] satisfies HttpHandler[];
