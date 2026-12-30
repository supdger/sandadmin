import { LoginPage } from '../page-objects/LoginPage';
import { ShellPage } from '../page-objects/ShellPage';
import { expectHealthyPage, openClientRoute, waitForMockApi, watchPageProblems } from '../support/browser';
import { adminAccount, testPluginCode } from '../support/env';
import { installN00RuntimeMock } from '../support/n00-runtime-mock';
import { expect, test } from '../support/test';

test.describe('@core 零插件纯净工作台', () => {
  test('未启用业务插件时核心首页、侧边栏、个人中心和系统管理都健康', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await page.goto('/login');
    await waitForMockApi(page);
    await installN00RuntimeMock(page, {
      plugins: [{ app: testPluginCode, name: '验收插件', state: 'disabled' }],
    });

    const login = new LoginPage(page);
    await login.expectVisible();
    await login.login(adminAccount.username, adminAccount.password);
    await page.waitForURL((url) => url.pathname !== '/login');

    const shell = new ShellPage(page);
    await shell.expectShellHealthy();
    await shell.expectMenuVisible('工作台');
    await shell.expectMenuHidden('验收插件');

    for (const path of ['/', '/preferences', '/profile', '/system/plugins', '/system/tasks']) {
      await openClientRoute(page, path);
      await expectHealthyPage(page, path === '/system/plugins' ? 10 : 20);
      await expect(page.locator('body')).not.toContainText('Cannot read properties');
      await expect(page.locator('body')).not.toContainText('TypeError');
    }
    assertNoProblems();
  });
});
