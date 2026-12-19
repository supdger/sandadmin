import { createElement, lazy } from 'react';
import type { RouteObject } from 'react-router';

import type { PluginModule } from '../registry';
import zhCN from './locales/zh-CN';

// sand-workflow 插件前端入口：构建期宿主把插件包 web/ 内容复制到
// admin-web/src/plugins/sand-workflow/ 后按目录收集，路由相对 /plugin/sand-workflow。
const routes: RouteObject[] = [
  { index: true, element: createElement(lazy(() => import('./pages/DefinitionListPage'))) },
  { path: 'designer', element: createElement(lazy(() => import('./pages/DesignerPage'))) },
  { path: 'designer/:definitionId', element: createElement(lazy(() => import('./pages/DesignerPage'))) },
  { path: 'tasks', element: createElement(lazy(() => import('./pages/TaskCenterPage'))) },
];

const sandWorkflow: PluginModule = {
  code: 'sand-workflow',
  permission: 'sand_workflow:page:read',
  routes,
  locales: { 'zh-CN': zhCN },
};

export default sandWorkflow;
