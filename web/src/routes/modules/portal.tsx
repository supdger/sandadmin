import type { RouteObject } from 'react-router';

import PortalAuthorizePage from '@/pages/portal/AuthorizePage';
import PortalLoginPage from '@/pages/portal/LoginPage';
import PortalPasswordResetPage from '@/pages/portal/PasswordResetPage';
import PortalRegisterPage from '@/pages/portal/RegisterPage';
import PortalSecurityCenterPage from '@/pages/portal/SecurityCenterPage';

export default [
  {
    path: '/portal/login',
    element: <PortalLoginPage />,
    handle: { public: true, title: 'SandIAM 登录' },
  },
  {
    path: '/portal/register',
    element: <PortalRegisterPage />,
    handle: { public: true, title: 'SandIAM 注册' },
  },
  {
    path: '/portal/password-reset',
    element: <PortalPasswordResetPage />,
    handle: { public: true, title: '找回密码' },
  },
  {
    path: '/portal/authorize',
    element: <PortalAuthorizePage />,
    handle: { public: true, title: '授权确认' },
  },
  {
    path: '/portal/security',
    element: <PortalSecurityCenterPage />,
    handle: { public: true, title: '个人安全中心' },
  },
] satisfies RouteObject[];
