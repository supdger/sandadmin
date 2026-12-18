// 认证入口按 v1 Cookie 会话写：登录、验证码、登出都走 /api/admin/v1，
// 响应体不携带 token。

import { adminGet, adminPost } from '@/lib/adminClient';
// SAND-DEV-BEGIN
import { apiGet, apiPost } from '@/lib/apiClient';
import { setToken } from '@/lib/authToken';
// SAND-DEV-END

export interface LoginParams {
  username: string;
  password: string;
  loginTicket?: string;
}

export interface LoginResult {
  user?: {
    id?: string;
    username?: string;
    nickname?: string;
    must_change_password?: boolean;
  };
  must_change_password?: boolean;
  first_setup?: boolean;
}

// SAND-DEV-BEGIN
export interface DevLoginAvailability {
  available: boolean;
  username?: string;
}
// SAND-DEV-END

interface CaptchaChallengePayload {
  captcha_id?: string;
  image_data_url?: string;
}

export interface CaptchaChallenge {
  captcha_id: string;
  image_data_url: string;
}

interface CaptchaVerifyPayload {
  login_ticket?: string;
}

let clearDevelopmentToken = (): void => {};
// SAND-DEV-BEGIN
if (import.meta.env.DEV) {
  clearDevelopmentToken = () => setToken(null);
}
// SAND-DEV-END

export async function getCaptcha(): Promise<CaptchaChallenge> {
  const data = await adminGet<CaptchaChallengePayload>('/auth/captcha');
  const captchaId = data.captcha_id;
  const imageUrl = data.image_data_url;
  if (!captchaId || !imageUrl) {
    throw new Error('验证码响应格式不完整');
  }
  return { captcha_id: captchaId, image_data_url: imageUrl };
}

/** 点选验证码验证成功后返回一次性 login_ticket，登录时随账号密码提交。 */
export async function verifyCaptcha(captchaId: string, points: number[]): Promise<string> {
  const data = await adminPost<CaptchaVerifyPayload>('/auth/captcha/verify', {
    captcha_id: captchaId,
    points,
  });
  const ticket = data.login_ticket;
  if (!ticket) {
    throw new Error('验证码响应格式不完整');
  }
  return ticket;
}

export async function login(params: LoginParams): Promise<LoginResult> {
  return adminPost<LoginResult>('/auth/login', {
    username: params.username,
    password: params.password,
    ...(params.loginTicket ? { login_ticket: params.loginTicket } : {}),
  });
}

// SAND-DEV-BEGIN
export async function getDevLoginAvailable(): Promise<DevLoginAvailability> {
  return apiGet<DevLoginAvailability>('/auth/dev-login/available');
}

export async function devLogin(): Promise<void> {
  const data = await apiPost<{ access_token: string }>('/auth/dev-login');
  setToken(data.access_token);
}
// SAND-DEV-END

export async function logout(): Promise<void> {
  try {
    await adminPost('/auth/logout');
  } finally {
    clearDevelopmentToken();
  }
}
