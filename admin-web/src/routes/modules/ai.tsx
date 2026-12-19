import type { RouteObject } from 'react-router';

import { KnowledgePage } from '@/pages/ai/knowledge/KnowledgePage';
import { SandAiWorkbenchPage } from '@/pages/ai/workbench/SandAiWorkbenchPage';
import { PATH_AI_KNOWLEDGE, PATH_AI_WORKBENCH } from '@/routes/paths';

// SandAI 域页面：对话工作台、知识库集合查看与检索调试。
const routes: RouteObject[] = [
  {
    path: PATH_AI_WORKBENCH,
    element: <SandAiWorkbenchPage />,
    handle: { title: 'ai:title', permission: 'ai:conversation:index' },
  },
  {
    path: PATH_AI_KNOWLEDGE,
    element: <KnowledgePage />,
    handle: { title: 'knowledge:title', permission: 'ai:knowledge:index' },
  },
];

export default routes;
