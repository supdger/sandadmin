import { LoginPage } from '../page-objects/LoginPage';
import { ShellPage } from '../page-objects/ShellPage';
import { dismissPopups, expectHealthyPage, loginAsAdmin, logout, watchPageProblems } from '../support/browser';
import { adminAccount } from '../support/env';
import { expect, test } from '../support/test';

test.describe('@core 登录、退出及会话失效', () => {
  test('登录成功后刷新仍保持会话，主动退出回到登录页', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    const login = new LoginPage(page);
    await login.open();
    const loginResponsePromise = page.waitForResponse((response) =>
      response.url().includes('/api/admin/v1/auth/login') && response.request().method() === 'POST',
    );
    await login.login(adminAccount.username, adminAccount.password);
    const loginResponse = await loginResponsePromise;
    const loginBody = (await loginResponse.json().catch(() => ({}))) as Record<string, unknown>;
    expect(JSON.stringify(loginBody), '登录响应正文不能带可保存的登录令牌').not.toMatch(/access[_-]?token|refresh[_-]?token|Bearer\s+[A-Za-z0-9]/i);

    await page.waitForURL((url) => url.pathname !== '/login');
    await dismissPopups(page);
    await expectHealthyPage(page);
    await page.reload();
    await dismissPopups(page);
    await expectHealthyPage(page);

    await logout(page);
    await login.expectVisible();
    const browserStorage = await page.evaluate(() => ({
      local: Object.keys(window.localStorage),
      session: Object.keys(window.sessionStorage),
    }));
    for (const key of [...browserStorage.local, ...browserStorage.session]) {
      expect(key.toLowerCase(), '退出后浏览器不能保存真实令牌').not.toContain('token');
    }
    assertNoProblems();
  });

  test('会话失效后平滑回登录页，不残留后台页面状态', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    await expectHealthyPage(page);

    await page.context().clearCookies();
    await page.evaluate(() => window.localStorage.removeItem('sandadmin.mockSessionUser'));
    await page.goto('/system/user');

    await page.waitForURL('**/login**');
    await new LoginPage(page).expectVisible();
    expect(page.url(), '回登录页时应记住原来想去的地址').toContain('redirect=');
    await expect(page.getByText('管理员').first()).toHaveCount(0);
    await expect(page.locator('aside')).toHaveCount(0);
    await new ShellPage(page).expectMenuHidden('系统管理');
    assertNoProblems();
  });
});
