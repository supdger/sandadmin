import type { RouteObject } from 'react-router';

import { SandAiWorkbenchPage } from '@/pages/ai/workbench/SandAiWorkbenchPage';

const routes: RouteObject[] = [
  {
    path: '/ai/workbench',
    element: <SandAiWorkbenchPage />,
    handle: { title: 'ai:title', permission: 'ai:conversation:index' },
  },
];

export default routes;
