import { adminGet, type AdminQuery } from '@/lib/adminClient';
import type { Id, Page } from './types';

export type LoginFailureReason =
  | 'bad_password'
  | 'disabled'
  | 'locked'
  | 'captcha_failed'
  | 'user_not_found'
  | 'rate_limited'
  | 'otp_invalid'
  | 'otp_expired';

export type LoginResultFilter = 'succeeded' | 'failed';

export interface LoginLog {
  id: Id;
  username_input: string;
  nickname: string | null;
  succeeded: boolean;
  reason: LoginFailureReason | null;
  ip: string;
  location: string;
  device_label: string;
  login_time: string;
}

export interface LoginLogPage extends Page<LoginLog> {
  scope: 'all' | 'self';
}

export interface LoginLogQuery extends AdminQuery {
  login_time_from?: string;
  login_time_to?: string;
  result?: LoginResultFilter;
  page?: number;
  page_size?: number;
}

export function listLoginLogs(query?: LoginLogQuery): Promise<LoginLogPage> {
  return adminGet<LoginLogPage>('/login-logs', { query });
}
