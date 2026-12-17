import { QueryClient } from '@tanstack/react-query';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { ME_QUERY_KEY } from '@/hooks/useMe';
import { getCurrentOrgId, setCurrentOrgId } from './orgContext';
import { clearSessionState, replaceSessionToken } from './sessionState';
import { getToken, setToken } from './authToken';
import { getTabsState, openTab, resetTabs } from '@/stores/tabs';

describe('sessionState', () => {
  afterEach(() => {
    clearSessionState();
    resetTabs();
  });

  it('统一清空令牌、组织上下文、业务缓存和工作标签', () => {
    const queryClient = new QueryClient();
    setToken('old-token');
    setCurrentOrgId('org-old');
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-old', permissions: ['*'] });
    queryClient.setQueryData(['v1', 'users'], { items: [{ id: 'u-old' }] });
    openTab({ key: '/system/user', path: '/system/user', title: '用户' });

    clearSessionState(queryClient);

    expect(getToken()).toBeNull();
    expect(getCurrentOrgId()).toBeNull();
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(queryClient.getQueryData(['v1', 'users'])).toBeUndefined();
    expect(getTabsState().tabs).toEqual([]);
    expect(getTabsState().activeKey).toBeNull();
  });

  it('替换令牌前先完成旧会话清理', () => {
    const queryClient = new QueryClient();
    setToken('old-token');
    setCurrentOrgId('org-old');
    queryClient.setQueryData(['v1', 'roles'], { items: [] });
    openTab({ key: '/rbac/role', path: '/rbac/role', title: '角色' });

    replaceSessionToken('new-token', queryClient);

    expect(getToken()).toBe('new-token');
    expect(getCurrentOrgId()).toBeNull();
    expect(queryClient.getQueryData(['v1', 'roles'])).toBeUndefined();
    expect(getTabsState().tabs).toEqual([]);
  });


  it('换号原子覆写共享令牌，不先删除旧令牌', () => {
    const removeSpy = vi.spyOn(Storage.prototype, 'removeItem');
    const setSpy = vi.spyOn(Storage.prototype, 'setItem');
    setToken('old-token');
    removeSpy.mockClear();
    setSpy.mockClear();

    replaceSessionToken('new-token', new QueryClient());

    const tokenRemoveCalls = removeSpy.mock.calls.filter(([key]) => key === 'sandadmin.token');
    const tokenSetCalls = setSpy.mock.calls.filter(([key]) => key === 'sandadmin.token');
    expect(tokenRemoveCalls).toEqual([]);
    expect(tokenSetCalls).toEqual([['sandadmin.token', 'new-token']]);
    expect(getToken()).toBe('new-token');
    removeSpy.mockRestore();
    setSpy.mockRestore();
  });
});
