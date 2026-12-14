import { describe, expect, it } from 'vitest';

import { resolveRequestCredentialMode } from './requestCredentials';

describe('resolveRequestCredentialMode', () => {
  it('includes browser credentials for same-origin API URLs', () => {
    expect(resolveRequestCredentialMode('/api/admin/v1/me')).toBe('include');
    expect(resolveRequestCredentialMode(`${window.location.origin}/api/admin/v1/me`)).toBe('include');
  });

  it('omits browser credentials for cross-origin API URLs', () => {
    expect(resolveRequestCredentialMode('https://api.example.test/api/admin/v1/me')).toBe('same-origin');
  });
});
