import type { PasswordPolicy } from '@/api/v1/security';

export interface PasswordStrengthResult {
  score: number;
  percent: number;
  missing: string[];
}

/** 纯计算密码强度；服务端仍是最终判定，前端只做即时反馈。 */
export function measurePasswordStrength(password: string, policy?: PasswordPolicy): PasswordStrengthResult {
  const minLength = policy?.min_length ?? 8;
  const missing: string[] = [];
  let score = 0;

  if (password.length >= minLength) {
    score += 2;
  } else {
    missing.push('length');
  }
  if (/[A-Za-z]/.test(password)) {
    score += 1;
  } else {
    missing.push('letter');
  }
  if (/\d/.test(password)) {
    score += 1;
  } else {
    missing.push('digit');
  }
  if (/[^A-Za-z0-9]/.test(password)) {
    score += 1;
  }
  if (/[a-z]/.test(password) && /[A-Z]/.test(password)) {
    score += 1;
  }
  if (password.length >= Math.max(12, minLength + 4)) {
    score += 1;
  }
  if (password.trim() === '') {
    score = 0;
  }

  return { score, percent: Math.round((score / 7) * 100), missing };
}
