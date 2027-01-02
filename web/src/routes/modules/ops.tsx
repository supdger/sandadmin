import type { RouteObject } from 'react-router';

import { ConfigTransferPage } from '@/pages/ops/config-transfer/ConfigTransferPage';
import { OpenPlatformPage } from '@/pages/ops/open-platform/OpenPlatformPage';
import { PluginEcosystemPage } from '@/pages/ops/plugin-ecosystem/PluginEcosystemPage';
import { TaskOpsPage } from '@/pages/ops/task-center/TaskOpsPage';

// 系统运维与生态治理独立路由：只挂新 pages/ops 页面，不复用槽位页面。
const routes: RouteObject[] = [
  {
    path: '/ops/config-transfer',
    element: <ConfigTransferPage />,
    handle: { title: 'ops:transfer.title', permission: 'ops:config-transfer:index' },
  },
  {
    path: '/ops/task-center',
    element: <TaskOpsPage />,
    handle: { title: 'ops:taskCenter.title', permission: 'ops:task:index' },
  },
  {
    path: '/ops/open-platform',
    element: <OpenPlatformPage />,
    handle: { title: 'ops:openPlatform.title', permission: 'ops:open-platform:index' },
  },
  {
    path: '/ops/plugin-ecosystem',
    element: <PluginEcosystemPage />,
    handle: { title: 'ops:plugins.title', permission: 'ops:plugin-ecosystem:index' },
  },
];

export default routes;
