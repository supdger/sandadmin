import type { RouteObject } from 'react-router';

import LoginPage from '@/pages/auth/LoginPage';
import SecurityLoginPage from '@/pages/security/login/SecurityLoginPage';
import ForceChangePasswordPage from '@/pages/security/password/ForceChangePasswordPage';

// Bare public routes — no shell, no auth guard. The force-change page
// self-checks the token via useMe and bounces to /login when absent.
export default [
  {
    path: '/login',
    // 开发态保留原免登录入口；生产构建使用安全登录页。
    element: import.meta.env.DEV ? <LoginPage /> : <SecurityLoginPage />,
    handle: { public: true, title: '登录' },
  },
  {
    path: '/force-change-password',
    element: <ForceChangePasswordPage />,
    handle: { public: true, title: '修改密码' },
  },
] satisfies RouteObject[];
