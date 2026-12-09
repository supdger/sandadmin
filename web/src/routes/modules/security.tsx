import type { RouteObject } from 'react-router';

import SecurityLoginPage from '@/pages/security/login/SecurityLoginPage';
import { MfaSecurityPage } from '@/pages/security/mfa/MfaSecurityPage';
import ForceChangePasswordPage from '@/pages/security/password/ForceChangePasswordPage';
import RecoveryRequestPage from '@/pages/security/recovery/RecoveryRequestPage';
import RecoveryResetPage from '@/pages/security/recovery/RecoveryResetPage';

// 安全登录、安全中心与找回密码页面。强制改密的 canonical 路径仍在 auth.tsx，
// 页面实现复用 security/ 下的新版本，避免改动既有批 1 页面文件。
export default [
  {
    path: '/security/login',
    element: <SecurityLoginPage />,
    handle: { public: true, title: '登录' },
  },
  {
    path: '/security/force-change-password',
    element: <ForceChangePasswordPage />,
    handle: { public: true, title: '修改密码' },
  },
  {
    path: '/security/recovery',
    element: <RecoveryRequestPage />,
    handle: { public: true, title: '找回密码' },
  },
  {
    path: '/security/recovery/reset',
    element: <RecoveryResetPage />,
    handle: { public: true, title: '重置密码' },
  },
  {
    // 后端邮件契约生成的落地地址是 /recovery/reset#token=...，保留这个别名。
    path: '/recovery/reset',
    element: <RecoveryResetPage />,
    handle: { public: true, title: '重置密码' },
  },
  {
    path: '/security/mfa',
    element: <MfaSecurityPage />,
    handle: { title: '账号安全' },
  },
] satisfies RouteObject[];
