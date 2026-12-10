import { useEffect, useMemo } from 'react';

import { ConfigProvider } from '@douyinfe/semi-ui';
import zh_CN from '@douyinfe/semi-ui/lib/es/locale/source/zh_CN';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider } from 'react-router';

import { SystemErrorHost } from '@/components/SystemErrorHost';
import { createAppRouter } from '@/routes';
import { bindGlobalEvents } from './globalEvents';

const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      retry: 1,
      refetchOnWindowFocus: false,
    },
  },
});

export function App() {
  const router = useMemo(() => createAppRouter(), []);
  useEffect(() => bindGlobalEvents(router, queryClient), [router]);
  return (
    <ConfigProvider locale={zh_CN}>
      <QueryClientProvider client={queryClient}>
        <RouterProvider router={router} />
        <SystemErrorHost />
      </QueryClientProvider>
    </ConfigProvider>
  );
}
