import type { RouteObject } from 'react-router';

import { SandAiStudioPage } from '@/pages/ai/studio/SandAiStudioPage';

const routes: RouteObject[] = [
  {
    path: '/ai/studio',
    element: <SandAiStudioPage />,
    handle: { title: 'ai:title', permission: 'ai:studio:index' },
  },
];

export default routes;
