import { QueryClient } from '@tanstack/react-query';
import { http, HttpResponse } from 'msw';
import { beforeEach, describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { clearToken, getToken, setToken } from '@/lib/authToken';
import { getCurrentOrgId, setCurrentOrgId } from '@/lib/orgContext';
import { replaceSessionToken } from '@/lib/sessionState';
import { __authMock } from '@/mocks/handlers/auth';
import { server } from '@/mocks/server';
import { getTabsState, openTab, resetTabs } from '@/stores/tabs';
import { devLogin, login, logout } from './auth';

// 用例按真后端契约断言：响应 data 为 snake_case
// （{token_type, access_token, refresh_token, expires_in, must_change_password}），
// MSW 桩的形状与该契约一致。
describe('auth api token contract', () => {
  beforeEach(() => {
    clearToken();
    setCurrentOrgId(null);
    resetTabs();
    __authMock.reset();
  });

  it('parses the snake_case login payload and stores access_token', async () => {
    const result = await login({ username: 'admin', password: 'Admin@123456' });

    expect(result.token_type).toBe('Bearer');
    expect(result.access_token).toBe('mock-admin-token');
    expect(result.must_change_password).toBe(false);
    expect(getToken()).toBe('mock-admin-token');
  });

  it('surfaces must_change_password=true for accounts that must reset', async () => {
    const result = await login({ username: 'newbie', password: 'Admin@123456' });

    expect(result.must_change_password).toBe(true);
    expect(getToken()).toBe('mock-newbie-token');
  });

  it('parses the snake_case dev-login payload and stores access_token', async () => {
    const result = await devLogin();

    expect(result.access_token).toBe('mock-admin-token');
    expect(result.must_change_password).toBe(false);
    expect(getToken()).toBe('mock-admin-token');
  });

  it('logout 完成时清理仍是同一代的会话态', async () => {
    const queryClient = new QueryClient();
    setToken('token-a');
    setCurrentOrgId('org-a');
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-a' });
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });

    await logout(queryClient);

    expect(getToken()).toBeNull();
    expect(getCurrentOrgId()).toBeNull();
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(getTabsState().tabs).toEqual([]);
  });

  it('A 的 logout 迟到返回 401 时不清掉 B 刚登录的会话态', async () => {
    let logoutRequested = false;
    let resolveLogout!: (response: Response) => void;
    server.use(
      http.post(`${env.apiBaseUrl}/auth/logout`, () => {
        logoutRequested = true;
        return new Promise<Response>((resolve) => {
          resolveLogout = resolve;
        });
      }),
    );
    const queryClient = new QueryClient();
    setToken('token-a');

    const pending = logout(queryClient);
    await vi.waitFor(() => expect(logoutRequested).toBe(true));

    replaceSessionToken('token-b', queryClient);
    setCurrentOrgId('org-b');
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-b' });
    openTab({ key: '/workbench', path: '/workbench', title: '工作台' });

    resolveLogout(HttpResponse.json(
      { code: 401, message: '旧账号会话已过期', request_id: 'req-late-logout' },
      { status: 401 },
    ));
    await expect(pending).rejects.toMatchObject({ status: 401 });

    expect(getToken()).toBe('token-b');
    expect(getCurrentOrgId()).toBe('org-b');
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toEqual({ id: 'u-b' });
    expect(getTabsState().tabs).toEqual([
      expect.objectContaining({ key: '/workbench', path: '/workbench', title: '工作台' }),
    ]);
  });
});
