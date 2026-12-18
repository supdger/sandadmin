import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, getToken } from '@/lib/authToken';
import { __authMock } from '@/mocks/handlers/auth';
import { login } from './auth';
import { devLogin } from './devLoginApi';

// 标准登录是 Cookie 会话：响应和本地存储都不应出现 access_token。
// dev-login 是开发期 Bearer 例外，只验证它不会外溢到标准登录。
describe('auth api session contract', () => {
  beforeEach(() => {
    clearToken();
    __authMock.reset();
  });

  it('logs in without exposing or storing a token', async () => {
    const result = await login({ username: 'admin', password: 'Admin@123456' });

    expect(result.must_change_password).toBe(false);
    expect(result).not.toHaveProperty('access_token');
    expect(result).not.toHaveProperty('refresh_token');
    expect(getToken()).toBeNull();
  });

  it('surfaces must_change_password=true for accounts that must reset', async () => {
    const result = await login({ username: 'newbie', password: 'Admin@123456' });

    expect(result.must_change_password).toBe(true);
    expect(getToken()).toBeNull();
  });

  it('keeps dev-login as the explicit development-only bearer exception', async () => {
    await devLogin();

    expect(getToken()).toBe('mock-admin-token');
  });
});
