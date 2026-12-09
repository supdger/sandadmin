import type { RouteObject } from 'react-router';

import LoginPage from '@/pages/auth/LoginPage';
import SecurityLoginPage from '@/pages/security/login/SecurityLoginPage';
import ForceChangePasswordPage from '@/pages/security/password/ForceChangePasswordPage';
import { PATH_FORCE_CHANGE_PASSWORD, PATH_LOGIN } from '../paths';

// Bare public routes — no shell, no auth guard. The force-change page
// self-checks the token via useMe and bounces to /login when absent.
export default [
  {
    path: PATH_LOGIN,
    // 开发态保留原免登录入口；生产构建使用安全登录页。
    element: import.meta.env.DEV ? <LoginPage /> : <SecurityLoginPage />,
    handle: { public: true, title: 'auth:login.title' },
  },
  {
    path: PATH_FORCE_CHANGE_PASSWORD,
    element: <ForceChangePasswordPage />,
    handle: { public: true, title: 'security:routes.forceChange' },
  },
] satisfies RouteObject[];
