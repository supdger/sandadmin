import type { RouteObject } from 'react-router';

import { AuditLogsPage } from '@/pages/system/security/auditLogs/AuditLogsPage';
import { LoginLogsPage } from '@/pages/system/security/loginLogs/LoginLogsPage';
import { OnlineUsersPage } from '@/pages/system/security/onlineUsers/OnlineUsersPage';
import {
  PATH_SYSTEM_AUDIT_LOG,
  PATH_SYSTEM_LOGIN_LOG,
  PATH_SYSTEM_ONLINE_USERS,
} from '../paths';

const routes: RouteObject[] = [
  {
    path: PATH_SYSTEM_LOGIN_LOG,
    element: <LoginLogsPage />,
    handle: { title: 'securityLogs:login.title', permission: 'system:login-log:index' },
  },
  {
    path: PATH_SYSTEM_ONLINE_USERS,
    element: <OnlineUsersPage />,
    handle: { title: 'securityLogs:online.title', permission: 'system:online-user:index' },
  },
  {
    path: PATH_SYSTEM_AUDIT_LOG,
    element: <AuditLogsPage />,
    handle: { title: 'securityLogs:audit.title', permission: 'system:audit-log:index' },
  },
];

export default routes;
