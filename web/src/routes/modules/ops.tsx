import type { RouteObject } from 'react-router';

import { ConfigTransferPage } from '@/pages/ops/config-transfer/ConfigTransferPage';
import { OpenPlatformPage } from '@/pages/ops/open-platform/OpenPlatformPage';
import { PluginEcosystemPage } from '@/pages/ops/plugin-ecosystem/PluginEcosystemPage';
import { TaskOpsPage } from '@/pages/ops/task-center/TaskOpsPage';
import {
  PATH_OPS_CONFIG_TRANSFER,
  PATH_OPS_OPEN_PLATFORM,
  PATH_OPS_PLUGIN_ECOSYSTEM,
  PATH_OPS_TASK_CENTER,
} from '../paths';

// 系统运维与生态治理独立路由：只挂新 pages/ops 页面，不复用槽位页面。
const routes: RouteObject[] = [
  {
    path: PATH_OPS_CONFIG_TRANSFER,
    element: <ConfigTransferPage />,
    handle: { title: 'ops:transfer.title', permission: 'ops:config-transfer:index' },
  },
  {
    path: PATH_OPS_TASK_CENTER,
    element: <TaskOpsPage />,
    handle: { title: 'ops:taskCenter.title', permission: 'ops:task:index' },
  },
  {
    path: PATH_OPS_OPEN_PLATFORM,
    element: <OpenPlatformPage />,
    handle: { title: 'ops:openPlatform.title', permission: 'ops:open-platform:index' },
  },
  {
    path: PATH_OPS_PLUGIN_ECOSYSTEM,
    element: <PluginEcosystemPage />,
    handle: { title: 'ops:plugins.title', permission: 'ops:plugin-ecosystem:index' },
  },
];

export default routes;
