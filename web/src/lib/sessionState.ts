import type { QueryClient } from '@tanstack/react-query';

import { closeAllTabs } from '@/stores/tabs';
import { clearToken, setToken } from './authToken';
import { setCurrentOrgId } from './orgContext';
import { appQueryClient } from './queryClient';

/**
 * 会话本地态清理入口。权限与用户数据在 React Query 缓存里，
 * 组织上下文随令牌清理，工作标签是页面级业务态；换账号或会话结束时
 * 必须一起清掉。跨标签页换号只清缓存，不回写别的标签页刚写入的新令牌。
 */
export function clearSessionCacheState(queryClient: QueryClient = appQueryClient): void {
  setCurrentOrgId(null);
  closeAllTabs();
  // 先取消旧账号在途查询，避免慢响应在清空后把旧数据写回缓存。
  void queryClient.cancelQueries();
  queryClient.clear();
}

export function clearSessionState(queryClient: QueryClient = appQueryClient): void {
  clearToken();
  clearSessionCacheState(queryClient);
}

/** 清旧账号本地态后直接原子覆写新令牌，避免跨标签页先看到一条令牌删除事件。 */
export function replaceSessionToken(token: string, queryClient?: QueryClient): void {
  clearSessionCacheState(queryClient);
  setToken(token);
}
