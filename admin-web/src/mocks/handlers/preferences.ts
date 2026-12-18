import { http, type HttpHandler } from 'msw';

import { env } from '@/config/env';
import { mockUserForRequest } from './auth';
import { fail, ok } from './_shared';

const base = env.apiBaseUrl;

let stored: Record<string, unknown> = { theme: 'auto' };


export default [
  http.get(`${base}/me/preferences`, ({ request }) => {
    const user = mockUserForRequest(request);
    if (!user) {
      return fail(4010, '登录已过期，请重新登录');
    }
    return ok({ ...stored });
  }),

  http.put(`${base}/me/preferences`, async ({ request }) => {
    const user = mockUserForRequest(request);
    if (!user) {
      return fail(4010, '登录已过期，请重新登录');
    }
    const body = (await request.json()) as Record<string, unknown>;
    stored = { ...stored, ...body };
    return ok(null);
  }),
] satisfies HttpHandler[];
