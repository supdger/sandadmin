import type { RouteObject } from 'react-router';

import { MenusPage } from '@/pages/rbac/menus/MenusPage';
import { RoleMembersPage } from '@/pages/rbac/members/RoleMembersPage';
import { RolePermissionPage } from '@/pages/rbac/role-permission/RolePermissionPage';
import { RolesPage } from '@/pages/rbac/roles/RolesPage';

// RBAC 页面：角色列表、单角色权限编辑器和菜单管理。
// `handle.title` 同时充当面包屑兜底——缺失的 i18n key 会原样渲染。
// 权限编辑器不进菜单。
const routes: RouteObject[] = [
  {
    path: '/system/role',
    element: <RolesPage />,
    handle: { title: 'rbac:roles.title', permission: 'system:role:index' },
  },
  {
    path: '/system/role/:roleId/permission',
    element: <RolePermissionPage />,
    handle: { title: 'rbac:permission.breadcrumbSet', permission: 'system:role:permission:index' },
  },
  {
    path: '/system/role/:roleId/members',
    element: <RoleMembersPage />,
    handle: { title: 'iam:members.routeTitle', permission: ['system:role:index', 'system:user:index'] },
  },
  {
    path: '/system/menu',
    element: <MenusPage />,
    handle: { title: 'rbac:menus.title', permission: 'system:menu:index' },
  },
];

export default routes;
