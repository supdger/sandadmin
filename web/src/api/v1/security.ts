import { adminDelete, adminGet, adminPost } from '@/lib/adminClient';
import type { AdminRequestOptions } from '@/lib/adminClient';

export const MFA_STATUS_QUERY_KEY = ['security', 'mfa'] as const;

/** GET /me/mfa — 当前账号双因素状态。 */
export interface MfaStatus {
  enabled: boolean;
  required: boolean;
  required_reason: 'admin' | 'role' | null;
  pending_enrollment: boolean;
  recovery_codes_left: number;
  must_enroll_mfa: boolean;
  available_methods: string[];
}

/** POST /me/mfa/enrollments — 只用于当次绑定，离开绑定弹窗即丢弃。 */
export interface MfaEnrollmentStart {
  secret: string;
  otpauth_url: string;
}

export interface MfaEnrollmentConfirm {
  enabled: boolean;
  recovery_codes: string[];
}

export interface RecoveryCodeReplace {
  recovery_codes: string[];
}

export interface SudoVerifyResult {
  sudo_until_time: string;
}

export function getMfaStatus(options?: AdminRequestOptions<MfaStatus>): Promise<MfaStatus> {
  // 状态探测不是登录权威接口：401 由守卫/页面本地处理，避免旧开发身份链误触发全局登出。
  return adminGet<MfaStatus>('/me/mfa', { ...options, suppressErrorEvents: true });
}

export function startMfaEnrollment(): Promise<MfaEnrollmentStart> {
  return adminPost<MfaEnrollmentStart>('/me/mfa/enrollments');
}

export function confirmMfaEnrollment(code: string): Promise<MfaEnrollmentConfirm> {
  return adminPost<MfaEnrollmentConfirm>('/me/mfa/enrollments/confirm', { code });
}

export function replaceRecoveryCodes(): Promise<RecoveryCodeReplace> {
  return adminPost<RecoveryCodeReplace>('/me/mfa/recovery-codes');
}

export function disableMfa(): Promise<unknown> {
  return adminDelete('/me/mfa');
}

export function verifySudo(body: { password: string; code?: string }): Promise<SudoVerifyResult> {
  return adminPost<SudoVerifyResult>('/auth/sudo', body);
}
