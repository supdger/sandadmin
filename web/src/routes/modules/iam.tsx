import type { RouteObject } from 'react-router';

import { RoleMembersPage } from '@/pages/iam/members/RoleMembersPage';
import { IamRolePermissionPage } from '@/pages/iam/roles/IamRolePermissionPage';
import { IamRolesPage } from '@/pages/iam/roles/IamRolesPage';

// 多组织权限管理独立路由；不占用批 1 的 /system/role 路径。
export default [
  {
    path: '/iam/roles',
    element: <IamRolesPage />,
    handle: { title: '角色与数据权限', permission: 'system:role:index' },
  },
  {
    path: '/iam/roles/:roleId/permissions',
    element: <IamRolePermissionPage />,
    handle: { title: '配置角色权限', permission: 'system:role:permission:index' },
  },
  {
    path: '/iam/roles/:roleId/members',
    element: <RoleMembersPage />,
    handle: { title: '角色成员授权', permission: 'system:user:assign-role' },
  },
] satisfies RouteObject[];
