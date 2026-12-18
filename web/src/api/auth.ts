// v1 登录是 Cookie 会话制：响应体不出现可读 token，浏览器靠 HttpOnly Cookie
// 调用后续接口。开发一键登录仍是显式开发选项，暂保留旧 Bearer 发牌兼容链。
// SAND-DEV-BEGIN
import { apiGet, apiPost } from '@/lib/apiClient';
// SAND-DEV-END
import { adminGet, adminPost } from '@/lib/adminClient';
import { clearToken } from '@/lib/authToken';
// SAND-DEV-BEGIN
import { setToken } from '@/lib/authToken';
// SAND-DEV-END
import type { User } from '@/api/v1/users';

export interface LoginParams {
  username: string;
  password: string;
  /** 点选验证码核验通过后服务端承认的一次性票据。 */
  loginTicket?: string;
}

/** `/api/admin/v1/auth/login` 的 data；session token 只在 Set-Cookie 中。 */
export interface LoginResult {
  token_type: string;
  expires_in: number;
  must_change_password: boolean;
  first_setup: boolean;
  user: User;
}

/** 开发一键登录的旧发牌形状（仅开发构建使用）。 */
export interface DevLoginResult {
  token_type: string;
  access_token: string;
  refresh_token?: string;
  expires_in?: number;
  must_change_password: boolean;
}

// SAND-DEV-BEGIN
export interface DevLoginAvailability {
  available: boolean;
  username?: string;
}
// SAND-DEV-END

export interface PasswordPolicy {
  minLength: number;
  requireMixedCase: boolean;
  requireDigit: boolean;
  requireSymbol: boolean;
  historyCheckCount: number;
}

export function login(p: LoginParams): Promise<LoginResult> {
  return adminPost<LoginResult>('/auth/login', {
    username: p.username,
    password: p.password,
    login_ticket: p.loginTicket,
  });
}

export function getAuthMe(): Promise<User> {
  return adminGet<User>('/auth/me');
}

// SAND-DEV-BEGIN
// 查询失败一律按不可用处理：开发体验是附加能力，不能让登录页因为它打不开。
export async function getDevLoginAvailable(): Promise<DevLoginAvailability> {
  try {
    return await apiGet<DevLoginAvailability>('/auth/dev-login/available');
  } catch {
    return { available: false };
  }
}

// 开发一键登录仍是旧令牌链；真实账号密码登录不使用这里。
export async function devLogin(): Promise<DevLoginResult> {
  const data = await apiPost<DevLoginResult>('/auth/dev-login');
  setToken(data.access_token);
  return data;
}
// SAND-DEV-END

export async function logout(): Promise<void> {
  try {
    await adminPost('/auth/logout');
  } finally {
    clearToken();
  }
}

/** 密码登录固定先过点选验证；核验票据一次性，后端原子消费。 */
export function getCaptcha(): Promise<{ captchaId: string; imageDataUrl: string }> {
  return adminGet('/auth/captcha');
}

interface CaptchaVerifyResult {
  verified: boolean;
  login_ticket: string;
}

export async function verifyCaptcha(captchaId: string, points: number[]): Promise<boolean> {
  const result = await adminPost<CaptchaVerifyResult>('/auth/captcha/verify', { captchaId, points });
  return result.verified === true;
}

interface PasswordPolicyPayload {
  min_length: number;
  require_letter: boolean;
  require_digit: boolean;
  forbid_weak: boolean;
  forbid_same_as_username: boolean;
  forbid_same_as_previous: number;
}

export async function getPasswordPolicy(): Promise<PasswordPolicy> {
  const payload = await adminGet<PasswordPolicyPayload>('/auth/password-policy');
  return {
    minLength: payload.min_length,
    requireMixedCase: false,
    requireDigit: payload.require_digit,
    requireSymbol: false,
    historyCheckCount: payload.forbid_same_as_previous,
  };
}

export function forceChangePassword(oldPassword: string, newPassword: string): Promise<void> {
  return adminPost('/auth/password/change', { old_password: oldPassword, new_password: newPassword });
}
