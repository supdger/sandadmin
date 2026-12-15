import { QueryClient } from '@tanstack/react-query';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { adminGet, resetAuthzVersion } from '@/lib/adminClient';
import { eventBus } from '@/lib/eventBus';
import { server } from '@/mocks/server';
import { MY_MENUS_QUERY_KEY } from '@/api/v1/me';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { clearToken, getAuthSessionEpoch, getToken, setToken } from '@/lib/authToken';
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
    clearToken();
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

  it('其他标签页登出时同步清缓存、组织和工作标签并回登录页', () => {
    setToken('old-token');
    setCurrentOrgId('org-old');
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });
    const queryClient = new QueryClient();
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-old', permissions: ['*'] });
    queryClient.setQueryData(['v1', 'users'], { items: [{ id: 'u-old' }] });
    const router = fakeRouter('/system/user', '?x=1');
    const unbind = bindGlobalEvents(router, queryClient);
    const epochBefore = getAuthSessionEpoch();

    window.localStorage.removeItem('sandadmin.token');
    window.dispatchEvent(new StorageEvent('storage', {
      key: 'sandadmin.token',
      oldValue: 'old-token',
      newValue: null,
    }));

    expect(getAuthSessionEpoch()).toBeGreaterThan(epochBefore);
    expect(getToken()).toBeNull();
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(queryClient.getQueryData(['v1', 'users'])).toBeUndefined();
    expect(getCurrentOrgId()).toBeNull();
    expect(getTabsState().tabs).toEqual([]);
    expect(router.navigate).toHaveBeenCalledWith(
      `/login?redirect=${encodeURIComponent('/system/user?x=1')}`,
      { replace: true },
    );
    unbind();
  });

  it('其他标签页切换账号时同步清旧身份本地态且不覆盖新令牌', () => {
    setToken('old-token');
    setCurrentOrgId('org-old');
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });
    const queryClient = new QueryClient();
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-old', permissions: ['*'] });
    const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');
    const router = fakeRouter('/system/user');
    const unbind = bindGlobalEvents(router, queryClient);
    const epochBefore = getAuthSessionEpoch();

    window.localStorage.setItem('sandadmin.token', 'new-token');
    window.dispatchEvent(new StorageEvent('storage', {
      key: 'sandadmin.token',
      oldValue: 'old-token',
      newValue: 'new-token',
    }));

    expect(getAuthSessionEpoch()).toBeGreaterThan(epochBefore);
    expect(getToken()).toBe('new-token');
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(getCurrentOrgId()).toBeNull();
    expect(getTabsState().tabs).toEqual([]);
    expect(router.navigate).not.toHaveBeenCalled();
    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ME_QUERY_KEY });
    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: MY_MENUS_QUERY_KEY });
    unbind();
  });


  it('滞后的令牌删除事件不会反向清掉已写入的新令牌', () => {
    setToken('old-token');
    setCurrentOrgId('org-old');
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });
    const queryClient = new QueryClient();
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-old', permissions: ['*'] });
    const invalidateSpy = vi.spyOn(queryClient, 'invalidateQueries');
    const router = fakeRouter('/system/user');
    const unbind = bindGlobalEvents(router, queryClient);

    window.localStorage.setItem('sandadmin.token', 'new-token');
    window.dispatchEvent(new StorageEvent('storage', {
      key: 'sandadmin.token',
      oldValue: 'old-token',
      newValue: null,
    }));

    expect(getToken()).toBe('new-token');
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(getCurrentOrgId()).toBeNull();
    expect(getTabsState().tabs).toEqual([]);
    expect(router.navigate).not.toHaveBeenCalled();
    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: ME_QUERY_KEY });
    expect(invalidateSpy).toHaveBeenCalledWith({ queryKey: MY_MENUS_QUERY_KEY });
    unbind();
  });

  it('空令牌读取与另一标签页写入交错时不调用 removeItem 删新令牌', () => {
    setCurrentOrgId('org-old');
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });
    const queryClient = new QueryClient();
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-old', permissions: ['*'] });
    const router = fakeRouter('/system/user');
    const unbind = bindGlobalEvents(router, queryClient);
    window.localStorage.setItem('sandadmin.token', 'new-token');

    const originalGetItem = Storage.prototype.getItem;
    const getSpy = vi.spyOn(Storage.prototype, 'getItem').mockImplementation(
      function getItem(this: Storage, key: string) {
        return key === 'sandadmin.token' ? null : originalGetItem.call(this, key);
      },
    );
    const removeSpy = vi.spyOn(Storage.prototype, 'removeItem');
    removeSpy.mockClear();

    window.dispatchEvent(new StorageEvent('storage', {
      key: 'sandadmin.token',
      oldValue: 'old-token',
      newValue: null,
    }));

    getSpy.mockRestore();
    const tokenRemoveCalls = removeSpy.mock.calls.filter(([key]) => key === 'sandadmin.token');
    expect(tokenRemoveCalls).toEqual([]);
    expect(getToken()).toBe('new-token');
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(getCurrentOrgId()).toBeNull();
    expect(getTabsState().tabs).toEqual([]);
    expect(router.navigate).toHaveBeenCalledWith(
      `/login?redirect=${encodeURIComponent('/system/user')}`,
      { replace: true },
    );
    removeSpy.mockRestore();
    unbind();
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
