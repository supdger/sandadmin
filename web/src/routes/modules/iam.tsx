import type { RouteObject } from 'react-router';
import { Navigate } from 'react-router';

import { IamRoleMembersRedirect, IamRolePermissionRedirect } from '../legacyRedirects';

// PR #193 开发期的 /iam/* 深链保留为兼容别名；正式入口统一在
// /system/role，避免同一套角色与数据权限出现两套页面和两套菜单。
const routes: RouteObject[] = [
  {
    path: '/iam/roles',
    element: <Navigate to="/system/role" replace />,
    handle: { title: 'rbac:roles.title' },
  },
  {
    path: '/iam/roles/:roleId/permissions',
    element: <IamRolePermissionRedirect />,
    handle: { title: 'rbac:permission.breadcrumbSet' },
  },
  {
    path: '/iam/roles/:roleId/members',
    element: <IamRoleMembersRedirect />,
    handle: { title: 'iam:members.routeTitle' },
  },
];

export default routes;
