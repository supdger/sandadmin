import type { RouteObject } from 'react-router';

import { CasesPage } from '@/pages/lvxu/CasesPage';
import { KnowledgePage } from '@/pages/lvxu/KnowledgePage';
import { LvxuWorkbenchPage } from '@/pages/lvxu/LvxuWorkbenchPage';
import type { PluginModule } from '../registry';
import { PluginPermissionPage } from './PluginPermissionPage';

const workbench = (
  <PluginPermissionPage permission="lvxu:assistant:chat">
    <LvxuWorkbenchPage />
  </PluginPermissionPage>
);

// 律序菜单由插件菜单树下发到 /plugin/lvxu/*；宿主 /lvxu/* 直达路由在 routes/modules/lvxu.tsx。
const routes: RouteObject[] = [
  { index: true, element: workbench },
  { path: 'assistant', element: workbench },
  {
    path: 'cases',
    element: (
      <PluginPermissionPage permission="lvxu:case:index">
        <CasesPage />
      </PluginPermissionPage>
    ),
  },
  {
    path: 'knowledge',
    element: (
      <PluginPermissionPage permission="lvxu:knowledge:index">
        <KnowledgePage />
      </PluginPermissionPage>
    ),
  },
];

const lvxu: PluginModule = {
  code: 'lvxu',
  routes,
  anyPermissions: ['lvxu:assistant:chat', 'lvxu:case:index', 'lvxu:knowledge:index'],
};

export default lvxu;
