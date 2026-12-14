import { useEffect, useMemo } from 'react';

import { ConfigProvider } from '@douyinfe/semi-ui';
import zh_CN from '@douyinfe/semi-ui/lib/es/locale/source/zh_CN';
import { QueryClientProvider } from '@tanstack/react-query';
import { RouterProvider } from 'react-router';

import { appQueryClient } from '@/lib/queryClient';
import { createAppRouter } from '@/routes';
import { bindGlobalEvents } from './globalEvents';

export function App() {
  const router = useMemo(() => createAppRouter(), []);
  useEffect(() => bindGlobalEvents(router, appQueryClient), [router]);
  return (
    <ConfigProvider locale={zh_CN}>
      <QueryClientProvider client={appQueryClient}>
        <RouterProvider router={router} />
      </QueryClientProvider>
    </ConfigProvider>
  );
}
