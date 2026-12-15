import { createElement, lazy } from 'react';
import type { RouteObject } from 'react-router';
import { Navigate } from 'react-router';

import type { PluginModule } from '../registry';
import zhCN from './locales/zh-CN';

const routes: RouteObject[] = [
  { index: true, element: <Navigate to="assets" replace /> },
  { path: 'assets', element: createElement(lazy(() => import('./pages/AssetsPage'))) },
  { path: 'contracts', element: createElement(lazy(() => import('./pages/ContractsPage'))) },
];

const sandOa: PluginModule = {
  code: 'sand-oa',
  permission: 'sand_oa:asset:index',
  routes,
  locales: { 'zh-CN': zhCN },
};

export default sandOa;
