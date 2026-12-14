import type { RouteObject } from 'react-router';

import { SettingsAppearancePage } from '@/pages/system/settings/SettingsAppearancePage';
import { PATH_SYSTEM_SETTINGS } from '../paths';

const routes: RouteObject[] = [
  {
    path: PATH_SYSTEM_SETTINGS,
    element: <SettingsAppearancePage />,
    handle: { title: 'systemSettings:title', permission: 'system:settings:index' },
  },
];

export default routes;
