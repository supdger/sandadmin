import { afterEach, describe, expect, it, vi } from 'vitest';
import { http, HttpResponse } from 'msw';

import { env } from '@/config/env';
import { AdminApiError } from '@/lib/adminClient';
import { clearToken, setToken } from '@/lib/authToken';
import { onAppEvent } from '@/lib/eventBus';
import { server } from '@/mocks/server';
import { getMfaStatus } from './security';

const base = `${env.apiBaseUrl}/admin/v1`;

describe('security API', () => {
  afterEach(() => {
    clearToken();
  });

  it('keeps an mfa status authentication failure local to the caller', async () => {
    setToken('dev-token');
    const handler = vi.fn();
    const unsubscribe = onAppEvent('session:expired', handler);
    server.use(
      http.get(`${base}/me/mfa`, () =>
        HttpResponse.json(
          { code: 'UNAUTHENTICATED', message: '请先登录', fields: {}, request_id: 't' },
          { status: 401 },
        ),
      ),
    );

    const error = await getMfaStatus().catch((reason: unknown) => reason);

    expect(error).toBeInstanceOf(AdminApiError);
    expect((error as AdminApiError).code).toBe('UNAUTHENTICATED');
    expect(handler).not.toHaveBeenCalled();
    unsubscribe();
  });
});
