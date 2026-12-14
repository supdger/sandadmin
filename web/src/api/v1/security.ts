import { adminDelete, adminGet, adminPost } from '@/lib/adminClient';
import type { PasswordRule } from './profile';

export const MFA_STATUS_QUERY_KEY = ['security', 'mfa'] as const;
export const PASSWORD_POLICY_QUERY_KEY = ['security', 'password-policy'] as const;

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

/** POST /me/mfa/enrollments — 明文密钥只在当次绑定响应出现。 */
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
  sudo_scope?: string;
}

/** GET /auth/password-policy — 服务端口令策略与到期状态。 */
export type PasswordPolicy = PasswordRule;

export function getMfaStatus(): Promise<MfaStatus> {
  return adminGet<MfaStatus>('/me/mfa');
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

export function disableMfa(): Promise<Record<string, never>> {
  return adminDelete<Record<string, never>>('/me/mfa');
}

export function verifySudo(body: { password: string; code?: string }): Promise<SudoVerifyResult> {
  return adminPost<SudoVerifyResult>('/auth/sudo', body);
}

export function getPasswordPolicy(): Promise<PasswordPolicy> {
  return adminGet<PasswordPolicy>('/auth/password-policy');
}

