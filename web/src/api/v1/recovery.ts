import { adminGet, adminPost } from '@/lib/adminClient';

/** GET /auth/recovery/capability — public channel discovery before login. */
export interface RecoveryCapability {
  available: boolean;
  channels: string[];
}

export interface RecoveryLinkResult {
  sent: boolean;
  channel: string;
  message: string;
}

export interface RecoveryVerification {
  valid: boolean;
  channel: string;
}

export interface RecoverySmsVerification {
  valid: boolean;
  channel: string;
  ticket: string;
}

export interface RecoveryResetResult {
  reset: boolean;
}

export function getRecoveryCapability(): Promise<RecoveryCapability> {
  return adminGet<RecoveryCapability>('/auth/recovery/capability');
}

export function requestRecoveryEmail(account: string): Promise<RecoveryLinkResult> {
  return adminPost<RecoveryLinkResult>('/auth/recovery/email-links', { account });
}

export function requestRecoverySms(account: string): Promise<RecoveryLinkResult> {
  return adminPost<RecoveryLinkResult>('/auth/recovery/sms-codes', { account });
}

export function verifyRecoveryToken(token: string): Promise<RecoveryVerification> {
  return adminPost<RecoveryVerification>('/auth/recovery/verifications', { token });
}

export function verifyRecoverySms(account: string, code: string): Promise<RecoverySmsVerification> {
  return adminPost<RecoverySmsVerification>('/auth/recovery/verifications', { account, code });
}

export function resetRecoveryPassword(token: string, newPassword: string, secondFactorCode = ''): Promise<RecoveryResetResult> {
  return adminPost<RecoveryResetResult>('/auth/recovery/password', {
    token,
    new_password: newPassword,
    second_factor: secondFactorCode.trim() === '' ? {} : { code: secondFactorCode.trim() },
  });
}
