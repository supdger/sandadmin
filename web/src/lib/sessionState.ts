import type { QueryClient } from '@tanstack/react-query';

import { closeAllTabs } from '@/stores/tabs';
import { clearToken, setToken } from './authToken';
import { appQueryClient } from './queryClient';

/**
 * 会话本地态的唯一清理入口。权限与用户数据在 React Query 缓存里，
 * 组织上下文随令牌清理，工作标签是页面级业务态；换账号或会话结束时
 * 必须一起清掉，不能只换新令牌。
 */
export function clearSessionState(queryClient: QueryClient = appQueryClient): void {
  clearToken();
  closeAllTabs();
  // 先取消旧账号在途查询，避免慢响应在清空后把旧数据写回缓存。
  void queryClient.cancelQueries();
  queryClient.clear();
}

/** 先清旧账号本地态再写新令牌，避免受保护页面读到上一账号缓存。 */
export function replaceSessionToken(token: string, queryClient?: QueryClient): void {
  clearSessionState(queryClient);
  setToken(token);
}
