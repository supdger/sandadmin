// 遗留（FE0 登录流）：仍走旧 apiClient + 旧信封。v1 契约的登录是 Cookie
// 会话制且返回结构不同（{user, must_change_password, first_setup} 无 token），
// 登录页改造属 FE0 范围；本文件不得再扩大对旧 client 的依赖。
// /me 已由 api/v1/me.ts 接管（adminClient + v1 信封）。
import type { QueryClient } from '@tanstack/react-query';

import { apiGet, apiPost } from '@/lib/apiClient';
import { getAuthSessionEpoch, getToken, isCurrentAuthEpoch } from '@/lib/authToken';
import { clearSessionState, replaceSessionToken } from '@/lib/sessionState';

export interface LoginParams {
  username: string;
  password: string;
  captchaId?: string;
  captchaAnswer?: number[];
}

// 后端发牌形状即 tinywan JwtToken::generateToken + must_change_password，
// 全为 snake_case；前端不做 case 转换。本机令牌兜底无 expires_in/refresh_token。
export interface LoginResult {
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

export async function login(p: LoginParams, queryClient?: QueryClient): Promise<LoginResult> {
  const data = await apiPost<LoginResult>('/auth/login', p);
  replaceSessionToken(data.access_token, queryClient);
  return data;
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

// 成功响应与 login() 同构，复用同一解析与写令牌路径；不可用时后端回 HTTP 404。
export async function devLogin(queryClient?: QueryClient): Promise<LoginResult> {
  const data = await apiPost<LoginResult>('/auth/dev-login');
  replaceSessionToken(data.access_token, queryClient);
  return data;
}
// SAND-DEV-END

export async function logout(queryClient?: QueryClient): Promise<void> {
  const sessionEpoch = getAuthSessionEpoch();
  const sessionToken = getToken();
  try {
    await apiPost('/auth/logout');
  } finally {
    // 请求在途期间可能已有另一账号登录；迟到响应只能清理发起时的那一代会话。
    if (isCurrentAuthEpoch(sessionEpoch) && getToken() === sessionToken) {
      clearSessionState(queryClient);
    }
  }
}

/** The UI only fetches a captcha once the failure counter reaches 3. */
export function getCaptcha(): Promise<{ captchaId: string; imageDataUrl: string }> {
  return apiGet('/auth/captcha');
}

export function verifyCaptcha(captchaId: string, points: number[]): Promise<boolean> {
  return apiPost<boolean>('/auth/captcha/verify', { captchaId, points });
}

export function getPasswordPolicy(): Promise<PasswordPolicy> {
  return apiGet('/auth/password/policy');
}

export function forceChangePassword(oldPassword: string, newPassword: string): Promise<void> {
  return apiPost('/auth/password/force-change', { oldPassword, newPassword });
}
