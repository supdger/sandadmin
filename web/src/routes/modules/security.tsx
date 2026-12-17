import type { RouteObject } from 'react-router';
import { Navigate } from 'react-router';

import SecurityLoginPage from '@/pages/security/login/SecurityLoginPage';
import { MfaSecurityPage } from '@/pages/security/mfa/MfaSecurityPage';
import RecoveryRequestPage from '@/pages/security/recovery/RecoveryRequestPage';
import RecoveryResetPage from '@/pages/security/recovery/RecoveryResetPage';
import {
  PATH_FORCE_CHANGE_PASSWORD,
  PATH_SECURITY_CHANGE_PASSWORD,
  PATH_SECURITY_LOGIN,
  PATH_SECURITY_MFA,
  PATH_SECURITY_RECOVERY,
  PATH_SECURITY_RECOVERY_RESET,
} from '../paths';

// 安全登录、安全中心与找回密码页面。强制改密只有一个 canonical 入口
// /force-change-password；/security/force-change-password 只作兼容跳转。
export default [
  {
    path: PATH_SECURITY_LOGIN,
    element: <SecurityLoginPage />,
    handle: { public: true, title: 'security:routes.login' },
  },
  {
    path: PATH_SECURITY_CHANGE_PASSWORD,
    element: <Navigate to={PATH_FORCE_CHANGE_PASSWORD} replace />,
    handle: { public: true, title: 'security:routes.forceChange' },
  },
  {
    path: PATH_SECURITY_RECOVERY,
    element: <RecoveryRequestPage />,
    handle: { public: true, title: 'security:routes.recovery' },
  },
  {
    path: PATH_SECURITY_RECOVERY_RESET,
    element: <RecoveryResetPage />,
    handle: { public: true, title: 'security:routes.recoveryReset' },
  },
  {
    // 后端邮件契约生成的落地地址是 /recovery/reset#token=...，保留这个别名。
    path: '/recovery/reset',
    element: <RecoveryResetPage />,
    handle: { public: true, title: 'security:routes.recoveryReset' },
  },
  {
    path: PATH_SECURITY_MFA,
    element: <MfaSecurityPage />,
    handle: { title: 'security:routes.mfa' },
  },
] satisfies RouteObject[];
