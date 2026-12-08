import type { RouteObject } from 'react-router';

import ForceChangePasswordPage from '@/pages/auth/ForceChangePasswordPage';
import LoginPage from '@/pages/auth/LoginPage';
import RecoveryRequestPage from '@/pages/auth/RecoveryRequestPage';
import RecoveryResetPage from '@/pages/auth/RecoveryResetPage';

// Bare public routes — no shell, no auth guard. The force-change page
// self-checks the token via useMe and bounces to /login when absent.
export default [
  {
    path: '/login',
    element: <LoginPage />,
    handle: { public: true, title: '登录' },
  },
  {
    path: '/force-change-password',
    element: <ForceChangePasswordPage />,
    handle: { public: true, title: '修改密码' },
  },
  {
    path: '/recovery',
    element: <RecoveryRequestPage />,
    handle: { public: true, title: '找回密码' },
  },
  {
    path: '/recovery/reset',
    element: <RecoveryResetPage />,
    handle: { public: true, title: '重置密码' },
  },
] satisfies RouteObject[];
