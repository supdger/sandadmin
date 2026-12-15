import { Toast } from '@douyinfe/semi-ui';
import type { QueryClient } from '@tanstack/react-query';

import { MY_MENUS_QUERY_KEY } from '@/api/v1/me';
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { subscribeAuthzVersion } from '@/lib/adminClient';
import { onAppEvent } from '@/lib/eventBus';
import { getToken } from '@/lib/authToken';
import { clearSessionCacheState, clearSessionState } from '@/lib/sessionState';
import { loginUrl, PATH_LOGIN, PATH_SECURITY_MFA } from '@/routes/paths';

/**
 * 全局事件接线：request 层发出的事件在这里转成路由跳转、
 * 缓存清理等框架动作。独立于组件树挂载——登录跳转不该依赖
 * 某个页面组件在场。
 *
 * - session:expired → 清会话缓存，跳登录页（带回来地址），
 *   提示用服务端 message，前端不自己编。
 * - session:token-changed → 同步清理其他标签页换号/登出留下的本地态。
 * - mfa:enrollment-required → 转安全中心强制绑定流程。
 * - X-Authz-Version 变化 → 失效用户与菜单缓存，让权限平滑刷新。
 */

/** 便于测试的最小路由形状；生产传入 createAppRouter() 的产物。 */
export interface NavigateTarget {
  state: { location: { pathname: string; search: string } };
  navigate: (to: string, opts?: { replace?: boolean }) => void;
}

export function bindGlobalEvents(router: NavigateTarget, queryClient: QueryClient): () => void {
  const offSession = onAppEvent('session:expired', ({ message }) => {
    const { pathname, search } = router.state.location;
    clearSessionState(queryClient);
    if (pathname !== PATH_LOGIN) {
      Toast.warning({ content: message });
      router.navigate(loginUrl(`${pathname}${search}`), { replace: true });
    }
  });
  const offTokenChanged = onAppEvent('session:token-changed', () => {
    const { pathname, search } = router.state.location;
    // storage 事件可能是滞后快照，能否登出只认此刻共享存储里的最新令牌。
    const latestToken = getToken();
    clearSessionCacheState(queryClient);
    if (latestToken === null) {
      // 空令牌通知只清理本页内存态；共享存储已为空，不能再 removeItem，
      // 否则另一标签页在读取后刚写入的新令牌会被这条滞后事件误删。
      if (pathname !== PATH_LOGIN) {
        router.navigate(loginUrl(`${pathname}${search}`), { replace: true });
      }
      return;
    }
    void queryClient.invalidateQueries({ queryKey: ME_QUERY_KEY });
    void queryClient.invalidateQueries({ queryKey: MY_MENUS_QUERY_KEY });
  });
  const offMfa = onAppEvent('mfa:enrollment-required', ({ message }) => {
    if (router.state.location.pathname !== PATH_SECURITY_MFA) {
      Toast.warning({ content: message });
      router.navigate(`${PATH_SECURITY_MFA}?enroll=required`, { replace: true });
    }
  });
  const offAuthz = subscribeAuthzVersion(() => {
    void queryClient.invalidateQueries({ queryKey: ME_QUERY_KEY });
    void queryClient.invalidateQueries({ queryKey: MY_MENUS_QUERY_KEY });
  });
  return () => {
    offSession();
    offTokenChanged();
    offMfa();
    offAuthz();
  };
}

