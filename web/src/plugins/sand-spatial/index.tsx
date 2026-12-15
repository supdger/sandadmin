import { createElement, lazy } from 'react';
import type { RouteObject } from 'react-router';

import type { PluginModule } from '../registry';
import zhCN from './floorplan/locales/zh-CN';

const routes: RouteObject[] = [
  { index: true, element: createElement(lazy(() => import('./floorplan/FloorPlanEditorPage'))) },
  { path: 'floorplan', element: createElement(lazy(() => import('./floorplan/FloorPlanEditorPage'))) },
  { path: 'floorplan/:floorNodeId', element: createElement(lazy(() => import('./floorplan/FloorPlanEditorPage'))) },
];

const sandSpatial: PluginModule = {
  code: 'sand-spatial',
  permission: 'sand_spatial:floor_plan:read',
  routes,
  locales: { 'zh-CN': zhCN },
};

export default sandSpatial;
