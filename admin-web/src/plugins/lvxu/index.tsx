import type { RouteObject } from 'react-router';

import { LvxuWorkbenchPage } from '@/pages/lvxu/LvxuWorkbenchPage';
import type { PluginModule } from '../registry';

// 律序自动菜单落在 /plugin/lvxu；这里把宿主已经实现的工作台挂进插件路由。
const routes: RouteObject[] = [{ index: true, element: <LvxuWorkbenchPage /> }];

const lvxu: PluginModule = {
  code: 'lvxu',
  permission: 'ai:conversation:chat',
  routes,
};

export default lvxu;
