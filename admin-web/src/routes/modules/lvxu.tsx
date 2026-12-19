import type { RouteObject } from 'react-router';

import { CasesPage } from '@/pages/lvxu/CasesPage';
import { KnowledgePage } from '@/pages/lvxu/KnowledgePage';
import { LvxuWorkbenchPage } from '@/pages/lvxu/LvxuWorkbenchPage';
import { PATH_LVXU_CASES, PATH_LVXU_KNOWLEDGE, PATH_LVXU_WORKBENCH } from '@/routes/paths';

// 律序域页面：案件管理、法规/案卷库与案件助手共用一组菜单入口。
const routes: RouteObject[] = [
  {
    path: PATH_LVXU_WORKBENCH,
    element: <LvxuWorkbenchPage />,
    handle: { title: 'lvxu:title', permission: 'lvxu:assistant:chat' },
  },
  {
    path: PATH_LVXU_CASES,
    element: <CasesPage />,
    handle: { title: 'lvxu:cases.title', permission: 'lvxu:case:index' },
  },
  {
    path: PATH_LVXU_KNOWLEDGE,
    element: <KnowledgePage />,
    handle: { title: 'lvxu:knowledgeAdmin.title', permission: 'lvxu:knowledge:index' },
  },
];

export default routes;
