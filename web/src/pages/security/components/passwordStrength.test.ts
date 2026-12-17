import { describe, expect, it } from 'vitest';

import type { PasswordPolicy } from '@/api/v1/security';
import { measurePasswordStrength } from './passwordStrength';

function policy(min_length: number): PasswordPolicy {
  return {
    tier: 'normal',
    min_length,
    require_letter: true,
    require_digit: true,
    forbid_weak: true,
    forbid_same_as_username: true,
    forbid_same_as_previous: 5,
    rotation_enabled: true,
    expire_days: 90,
    password_expired: false,
  };
}

describe('measurePasswordStrength', () => {
  it('按服务端最短长度标出缺字母和数字', () => {
    expect(measurePasswordStrength('abcde', policy(8))).toMatchObject({
      missing: ['length', 'digit'],
    });
  });

  it('长度、字母、数字、大小写和符号都满足时为满分', () => {
    expect(measurePasswordStrength('Abcdef12345!', policy(8))).toEqual({
      score: 7,
      percent: 100,
      missing: [],
    });
  });

  it('空白密码不是有效强度', () => {
    expect(measurePasswordStrength('        ').percent).toBe(0);
  });
});
