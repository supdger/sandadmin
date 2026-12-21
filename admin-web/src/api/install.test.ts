import { afterEach, describe, expect, it, vi } from 'vitest';

import { getEnvironmentCheck, getInstallStatus } from './install';

describe('install api', () => {
  afterEach(() => {
    vi.restoreAllMocks();
  });

  it('状态与环境检查 GET 请求在传入令牌时携带 X-Setup-Token 头', async () => {
    const fetchMock = vi
      .spyOn(globalThis, 'fetch')
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            code: 'OK',
            data: { installed: false, lock_exists: false, admin_exists: false },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        ),
      )
      .mockResolvedValueOnce(
        new Response(
          JSON.stringify({
            code: 'OK',
            data: { passed: true, items: [] },
          }),
          { status: 200, headers: { 'Content-Type': 'application/json' } },
        ),
      );

    const token = 'b'.repeat(64);
    await getInstallStatus(`  ${token}  `);
    await getEnvironmentCheck(token);

    expect(fetchMock).toHaveBeenCalledTimes(2);
    const statusInit = fetchMock.mock.calls[0]?.[1];
    const envInit = fetchMock.mock.calls[1]?.[1];
    expect((statusInit?.headers as Record<string, string>)['X-Setup-Token']).toBe(token);
    expect((envInit?.headers as Record<string, string>)['X-Setup-Token']).toBe(token);
  });

  it('未传令牌时不附加 X-Setup-Token 头', async () => {
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
      new Response(
        JSON.stringify({
          code: 'OK',
          data: { installed: false, lock_exists: false, admin_exists: false },
        }),
        { status: 200, headers: { 'Content-Type': 'application/json' } },
      ),
    );

    await getInstallStatus();

    const statusInit = fetchMock.mock.calls[0]?.[1];
    expect((statusInit?.headers as Record<string, string>)['X-Setup-Token']).toBeUndefined();
  });
});
