import { http, type HttpHandler } from 'msw';

import type { Preferences } from '@/api/preferences';
import { failV1, okV1, requireUser, v1Base } from './_v1';

let stored: Preferences = {
  theme: 'system',
  density: 'standard',
  tabs_enabled: false,
  sider_open: true,
  locale: 'zh-CN',
  email_notify: false,
};

export default [
  http.get(`${v1Base}/me/preferences`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    return okV1({ ...stored });
  }),

  http.put(`${v1Base}/me/preferences`, async ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as Partial<Preferences>;
    if (
      (body.theme !== undefined && !['light', 'dark', 'system'].includes(body.theme))
      || (body.density !== undefined && !['standard', 'compact'].includes(body.density))
      || (body.locale !== undefined && body.locale !== 'zh-CN')
    ) {
      return failV1(422, 'VALIDATION_FAILED', '提交的内容没有通过检查');
    }
    stored = { ...stored, ...body };
    return okV1({ ...stored });
  }),
] satisfies HttpHandler[];
