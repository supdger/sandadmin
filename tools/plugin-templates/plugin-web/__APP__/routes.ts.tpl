import { createElement, lazy } from 'react';
import type { RouteObject } from 'react-router';

export const pluginRoutes: RouteObject[] = [
  { index: true, element: createElement(lazy(() => import('./pages/RecordsPage'))) },
];
