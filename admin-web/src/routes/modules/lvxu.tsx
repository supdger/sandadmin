import type { RouteObject } from 'react-router';

import { LvxuWorkbenchPage } from '@/pages/lvxu/LvxuWorkbenchPage';
import { PATH_LVXU_WORKBENCH } from '@/routes/paths';

// 律序域页面：案件助手与法规/案卷快查一体化入口。
const routes: RouteObject[] = [
  {
    path: PATH_LVXU_WORKBENCH,
    element: <LvxuWorkbenchPage />,
    handle: { title: 'lvxu:title', permission: 'lvxu:assistant:chat' },
  },
];

export default routes;
