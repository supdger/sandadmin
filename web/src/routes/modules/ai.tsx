import type { RouteObject } from 'react-router';

import { SandAiStudioPage } from '@/pages/ai/studio/SandAiStudioPage';
import { PATH_AI_STUDIO } from '../paths';

const routes: RouteObject[] = [
  {
    path: PATH_AI_STUDIO,
    element: <SandAiStudioPage />,
    handle: { title: 'ai:title', permission: 'ai:studio:index' },
  },
];

export default routes;
