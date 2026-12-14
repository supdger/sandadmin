import { afterEach, describe, expect, it, vi } from 'vitest';

import { offlineSession, PortalApiError, safePortalNext } from './portal';

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('portal api', () => {
  it('只允许门户内部或授权端点作为登录后跳转地址', () => {
    expect(safePortalNext('/portal/security')).toBe('/portal/security');
    expect(safePortalNext('/api/iam/v1/oauth/authorize?client_id=c1')).toBe(
      '/api/iam/v1/oauth/authorize?client_id=c1',
    );
    expect(safePortalNext('https://evil.example')).toBe('/portal/security');
    expect(safePortalNext('//evil.example')).toBe('/portal/security');
    expect(safePortalNext('/admin/users')).toBe('/portal/security');
  });

  it('门户写操作带同源凭据与防跨站头', async () => {
    const fetchMock = vi.fn().mockResolvedValue(new Response('{"offline":true}', { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);

    await expect(offlineSession('123')).resolves.toEqual({ offline: true });
    expect(fetchMock).toHaveBeenCalledTimes(1);
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe('/api/iam/v1/users/me/sessions/123/offline');
    expect(init.credentials).toBe('same-origin');
    expect((init.headers as Record<string, string>)['X-Sandiam-Portal']).toBe('1');
  });

  it('把 SandIAM 错误体转成可读错误', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(
      '{"error":"invalid_request","error_description":"会话不存在或已下线"}',
      { status: 400 },
    )));

    const error = await offlineSession('123').catch((cause: unknown) => cause);
    expect(error).toBeInstanceOf(PortalApiError);
    expect((error as PortalApiError).code).toBe('invalid_request');
    expect((error as PortalApiError).message).toBe('会话不存在或已下线');
  });
});
