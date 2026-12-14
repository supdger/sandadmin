import { QueryClient } from '@tanstack/react-query';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { adminGet, resetAuthzVersion } from '@/lib/adminClient';
import { eventBus } from '@/lib/eventBus';
import { server } from '@/mocks/server';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { setToken, getToken } from '@/lib/authToken';
import { getCurrentOrgId, setCurrentOrgId } from '@/lib/orgContext';
import { getTabsState, openTab, resetTabs } from '@/stores/tabs';
import { bindGlobalEvents, type NavigateTarget } from './globalEvents';

function fakeRouter(pathname = '/system/user', search = ''): NavigateTarget {
  return {
    state: { location: { pathname, search } },
    navigate: vi.fn(),
  };
}

describe('bindGlobalEvents', () => {
  afterEach(() => {
    resetAuthzVersion();
    setCurrentOrgId(null);
    resetTabs();
  });

  it('navigates to the login page with the return address on session expiry', () => {
    setToken('mock-admin-token');
    setCurrentOrgId('org-old');
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });
    const queryClient = new QueryClient();
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u1' });
    queryClient.setQueryData(['v1', 'login-logs'], { items: [] });
    const router = fakeRouter('/system/user', '?x=1');
    const unbind = bindGlobalEvents(router, queryClient);

    eventBus.emit('session:expired', { message: '登录已过期' });

    expect(getToken()).toBeNull();
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(queryClient.getQueryData(['v1', 'login-logs'])).toBeUndefined();
    expect(getCurrentOrgId()).toBeNull();
    expect(getTabsState().tabs).toEqual([]);
    expect(router.navigate).toHaveBeenCalledWith(
      `/login?redirect=${encodeURIComponent('/system/user?x=1')}`,
      { replace: true },
    );
    unbind();
  });

  it('does not navigate when already on the login page', () => {
    const router = fakeRouter('/login');
    const unbind = bindGlobalEvents(router, new QueryClient());
    eventBus.emit('session:expired', { message: 'x' });
    expect(router.navigate).not.toHaveBeenCalled();
    unbind();
  });

  it('stops reacting after unbind', () => {
    const router = fakeRouter();
    const unbind = bindGlobalEvents(router, new QueryClient());
    unbind();
    eventBus.emit('session:expired', { message: 'x' });
    expect(router.navigate).not.toHaveBeenCalled();
  });

  it('权限版本变化后平滑失效用户和菜单缓存', async () => {
    resetAuthzVersion();
    const base = `${env.apiBaseUrl}/admin/v1`;
    server.use(
      http.get(`${base}/test/authz-once`, () =>
        HttpResponse.json(
          { code: 'OK', message: '操作成功', data: {}, request_id: 'r1' },
          { headers: { 'x-authz-version': '11' } },
        ),
      ),
      http.get(`${base}/test/authz-twice`, () =>
        HttpResponse.json(
          { code: 'OK', message: '操作成功', data: {}, request_id: 'r2' },
          { headers: { 'x-authz-version': '12' } },
        ),
      ),
    );
    const queryClient = new QueryClient();
    const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');
    const unbind = bindGlobalEvents(fakeRouter(), queryClient);

    await adminGet('/test/authz-once');
    expect(invalidateSpy).not.toHaveBeenCalled();
    await adminGet('/test/authz-twice');

    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ME_QUERY_KEY });
    unbind();
  });

  it('收到必须绑定 MFA 的错误后跳到账号安全页', () => {
    const router = fakeRouter('/system/user');
    const unbind = bindGlobalEvents(router, new QueryClient());

    eventBus.emit('mfa:enrollment-required', { message: '请先绑定双因素验证' });

    expect(router.navigate).toHaveBeenCalledWith('/security/mfa?enroll=required', { replace: true });
    unbind();
  });
});
