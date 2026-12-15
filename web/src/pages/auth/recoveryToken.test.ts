import { describe, expect, it } from 'vitest';

import { readRecoveryToken } from './recoveryToken';

describe('readRecoveryToken', () => {
  it('reads the token from the URL fragment', () => {
    expect(readRecoveryToken('#token=abc123')).toBe('abc123');
  });

  it('returns an empty string when absent and decodes escaped characters', () => {
    expect(readRecoveryToken('#other=1')).toBe('');
    expect(readRecoveryToken('#token=a%2Fb')).toBe('a/b');
  });
});
