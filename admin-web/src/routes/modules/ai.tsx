import type { RouteObject } from 'react-router';

import { KnowledgePage } from '@/pages/ai/knowledge/KnowledgePage';
import { PATH_AI_KNOWLEDGE } from '@/routes/paths';

// SandAI 域页面：知识库集合查看与检索调试。
const routes: RouteObject[] = [
  {
    path: PATH_AI_KNOWLEDGE,
    element: <KnowledgePage />,
    handle: { title: 'knowledge:title', permission: 'ai:knowledge:index' },
  },
];

export default routes;
