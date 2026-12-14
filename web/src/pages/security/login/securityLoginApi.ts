import { apiPost } from '@/lib/apiClient';
import { setToken } from '@/lib/authToken';

export interface SecurityLoginParams {
  username: string;
  password: string;
  captchaId?: string;
  captchaAnswer?: number[];
  mfa_ticket?: string;
  second_factor_code?: string;
}

/**
 * 登录响应的安全扩展字段都是可选的：未接 MFA 挑战的旧后端仍返回原令牌；
 * 返回 mfa_required 时 access_token 可能为空，前端只在有令牌时写入。
 */
export interface SecurityLoginResult {
  token_type?: string;
  access_token?: string;
  refresh_token?: string;
  expires_in?: number;
  must_change_password: boolean;
  mfa_required?: boolean;
  mfa_ticket?: string;
  available_methods?: string[];
}

export async function securityLogin(params: SecurityLoginParams): Promise<SecurityLoginResult> {
  const data = await apiPost<SecurityLoginResult>('/auth/login', params);
  // 生产会话以 HttpOnly Cookie 为准；本地开发链仍保留 Bearer 兜底，便于未迁完的旧 mock 联调。
  if (import.meta.env.DEV && typeof data.access_token === 'string' && data.access_token !== '') {
    setToken(data.access_token);
  }
  return data;
}
