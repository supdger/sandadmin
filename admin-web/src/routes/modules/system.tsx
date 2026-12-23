import type { RouteObject } from 'react-router';

import { AiProvidersPage } from '@/pages/system/ai-providers/AiProvidersPage';
import { AuditLogsPage } from '@/pages/system/logs/AuditLogsPage';
import { LoginLogsPage } from '@/pages/system/logs/LoginLogsPage';
import { PluginsPage } from '@/pages/system/plugins/PluginsPage';
import { SystemUpdatePage } from '@/pages/system/update/SystemUpdatePage';
import { TasksPage } from '@/pages/system/tasks/TasksPage';
import {
  PATH_SYSTEM_AI_PROVIDERS,
  PATH_SYSTEM_AUDIT_LOGS,
  PATH_SYSTEM_LOGIN_LOGS,
  PATH_SYSTEM_PLUGINS,
  PATH_SYSTEM_TASKS,
  PATH_SYSTEM_UPDATE,
} from '@/routes/paths';

// 系统域生命周期页面：插件管理、系统更新与任务中心。
const routes: RouteObject[] = [
  {
    path: PATH_SYSTEM_PLUGINS,
    element: <PluginsPage />,
    handle: { title: 'plugins:title', permission: 'system:plugin:index' },
  },
  {
    path: PATH_SYSTEM_UPDATE,
    element: <SystemUpdatePage />,
    handle: { title: 'systemUpdate:title', permission: 'system:update:index' },
  },
  {
    path: PATH_SYSTEM_TASKS,
    element: <TasksPage />,
    handle: { title: 'tasks:title', permission: 'system:task:index' },
  },
  {
    path: PATH_SYSTEM_LOGIN_LOGS,
    element: <LoginLogsPage />,
    handle: { title: 'logs:loginTitle', permission: 'system:login-log:index' },
  },
  {
    path: PATH_SYSTEM_AUDIT_LOGS,
    element: <AuditLogsPage />,
    handle: { title: 'logs:auditTitle', permission: 'system:audit-log:index' },
  },
  {
    path: PATH_SYSTEM_AI_PROVIDERS,
    element: <AiProvidersPage />,
    handle: { title: 'aiProviders:title', permission: 'ai:provider:index' },
  },
];

export default routes;
