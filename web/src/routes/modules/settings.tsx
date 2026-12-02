import type { RouteObject } from 'react-router';

import { SettingsAppearancePage } from '@/pages/system/settings/SettingsAppearancePage';

// 系统设置（外观与基础信息）。本批不挂菜单，直接地址 /system/settings 访问。
const routes: RouteObject[] = [
  {
    path: '/system/settings',
    element: <SettingsAppearancePage />,
    handle: { title: 'systemSettings:title', permission: 'system:param:index' },
  },
];

export default routes;
