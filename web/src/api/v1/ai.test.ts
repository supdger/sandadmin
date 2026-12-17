import { QueryClient } from '@tanstack/react-query';
import { http, HttpResponse } from 'msw';
import { afterEach, describe, expect, it, vi } from 'vitest';

import { env } from '@/config/env';
import { bindGlobalEvents } from '@/app/globalEvents';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { clearToken, getAuthSessionEpoch, getToken, setToken } from '@/lib/authToken';
import { onAppEvent } from '@/lib/eventBus';
import { getCurrentOrgId, setCurrentOrgId } from '@/lib/orgContext';
import { server } from '@/mocks/server';
import { getTabsState, openTab, resetTabs } from '@/stores/tabs';
import { streamSandAiMessage } from './ai';

const streamUrl = `${env.apiBaseUrl}/admin/v1/ai/conversations/c-1/messages/stream`;

describe('streamSandAiMessage', () => {
  afterEach(() => {
    clearToken();
    setCurrentOrgId(null);
    resetTabs();
  });

  it('流式请求收到当前会话的 401 时触发统一会话过期清理', async () => {
    server.use(
      http.post(streamUrl, () => HttpResponse.json({ message: '登录已过期' }, { status: 401 })),
    );
    const expiredHandler = vi.fn();
    const unsubscribe = onAppEvent('session:expired', expiredHandler);
    const onError = vi.fn();
    const queryClient = new QueryClient();
    const router = {
      state: { location: { pathname: '/ai/studio', search: '' } },
      navigate: vi.fn(),
    };
    const unbind = bindGlobalEvents(router, queryClient);
    setToken('token-a');
    setCurrentOrgId('org-a');
    queryClient.setQueryData(ME_QUERY_KEY, { id: 'u-a' });
    openTab({ key: '/ai/studio', path: '/ai/studio', title: 'AI' });

    await streamSandAiMessage('c-1', '你好', { onError });

    expect(expiredHandler).toHaveBeenCalledWith({ message: '登录已过期' });
    expect(onError).toHaveBeenCalledWith('登录已过期');
    expect(getToken()).toBeNull();
    expect(getCurrentOrgId()).toBeNull();
    expect(queryClient.getQueryData(ME_QUERY_KEY)).toBeUndefined();
    expect(getTabsState().tabs).toEqual([]);
    expect(router.navigate).toHaveBeenCalledWith('/login?redirect=%2Fai%2Fstudio', { replace: true });
    unsubscribe();
    unbind();
  });

  it('旧账号迟到的流式 401 不清理新登录账号', async () => {
    let releaseResponse!: () => void;
    const responseGate = new Promise<void>((resolve) => {
      releaseResponse = resolve;
    });
    server.use(
      http.post(streamUrl, async () => {
        await responseGate;
        return HttpResponse.json({ message: '旧账号会话已过期' }, { status: 401 });
      }),
    );
    const expiredHandler = vi.fn();
    const unsubscribe = onAppEvent('session:expired', expiredHandler);
    const onError = vi.fn();

    setToken('old-token');
    const pending = streamSandAiMessage('c-1', '你好', { onError });
    setToken('new-token');
    releaseResponse();
    await pending;

    expect(expiredHandler).not.toHaveBeenCalled();
    expect(onError).toHaveBeenCalledWith('旧账号会话已过期');
    expect(getToken()).toBe('new-token');
    unsubscribe();
  });


  it('共享令牌已换但 storage 事件未到时，流式迟到 401 不删新令牌', async () => {
    let releaseResponse!: () => void;
    const responseGate = new Promise<void>((resolve) => {
      releaseResponse = resolve;
    });
    server.use(
      http.post(streamUrl, async () => {
        await responseGate;
        return HttpResponse.json({ message: '旧账号会话已过期' }, { status: 401 });
      }),
    );
    const expiredHandler = vi.fn();
    const tokenChangedHandler = vi.fn();
    const offExpired = onAppEvent('session:expired', expiredHandler);
    const offTokenChanged = onAppEvent('session:token-changed', tokenChangedHandler);
    const onError = vi.fn();

    setToken('old-token');
    const epochBefore = getAuthSessionEpoch();
    const pending = streamSandAiMessage('c-1', '你好', { onError });
    window.localStorage.setItem('sandadmin.token', 'new-token');
    expect(getAuthSessionEpoch()).toBe(epochBefore);
    releaseResponse();
    await pending;

    expect(expiredHandler).not.toHaveBeenCalled();
    expect(tokenChangedHandler).toHaveBeenCalledWith({ hasToken: true });
    expect(onError).toHaveBeenCalledWith('旧账号会话已过期');
    expect(getToken()).toBe('new-token');
    offExpired();
    offTokenChanged();
  });
});
