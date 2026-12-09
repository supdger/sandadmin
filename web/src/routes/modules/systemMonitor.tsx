import type { RouteObject } from 'react-router';

import { ServiceMonitorPage } from '@/pages/system/monitor/ServiceMonitorPage';
import { PATH_SYSTEM_MONITOR } from '../paths';

const routes: RouteObject[] = [
  {
    path: PATH_SYSTEM_MONITOR,
    element: <ServiceMonitorPage />,
    handle: { title: 'serviceMonitor:title', permission: 'system:monitor:index' },
  },
];

export default routes;
