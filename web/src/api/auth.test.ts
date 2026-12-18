import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, getToken } from '@/lib/authToken';
import { __authMock } from '@/mocks/handlers/auth';
import { devLogin, login } from './auth';
import { getMe } from './v1/me';

// 真实登录走 v1 Cookie 会话：响应体没有 access_token，也不写本地令牌；
// 开发一键登录仍是显式开发选项，单独保留旧 Bearer 断言。
describe('auth api token contract', () => {
  beforeEach(() => {
    clearToken();
    __authMock.reset();
  });

  it('logs in with the v1 cookie-session payload and never stores a token', async () => {
    const result = await login({ username: 'admin', password: 'Admin@123456', loginTicket: __authMock.passCaptcha() });

    expect(result.token_type).toBe('Bearer');
    expect(result.expires_in).toBe(12 * 3600);
    expect(result.must_change_password).toBe(false);
    expect(result.first_setup).toBe(false);
    expect(result.user.username).toBe('admin');
    expect('access_token' in result).toBe(false);
    expect(getToken()).toBeNull();
    await expect(getMe()).resolves.toMatchObject({ username: 'admin' });
  });

  it('surfaces must_change_password=true for accounts that must reset', async () => {
    const result = await login({ username: 'newbie', password: 'Admin@123456', loginTicket: __authMock.passCaptcha() });

    expect(result.must_change_password).toBe(true);
    expect(getToken()).toBeNull();
  });

  it('parses the snake_case dev-login payload and stores access_token', async () => {
    const result = await devLogin();

    expect(result.access_token).toBe('mock-admin-token');
    expect(result.must_change_password).toBe(false);
    expect(getToken()).toBe('mock-admin-token');
  });
});
