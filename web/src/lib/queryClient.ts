import { QueryClient } from '@tanstack/react-query';

/** 应用唯一查询缓存；会话清理默认清这一份，页面测试仍可传入自己的 client。 */
export const appQueryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: 1,
      refetchOnWindowFocus: false,
    },
  },
});
