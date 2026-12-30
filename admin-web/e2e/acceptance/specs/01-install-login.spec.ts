import { InstallPage } from '../page-objects/InstallPage';
import { LoginPage } from '../page-objects/LoginPage';
import { ShellPage } from '../page-objects/ShellPage';
import { waitForMockApi, watchPageProblems } from '../support/browser';
import { adminAccount, installToken, isRealAcceptance } from '../support/env';
import { installSetupMock } from '../support/setup-mock';
import { expect, test } from '../support/test';

test.describe('@core 首次安装至登录', () => {
  test('完成安装向导后进入登录页并登录后台首页', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(
      isRealAcceptance && process.env.SAND_ACCEPTANCE_INSTALLABLE !== '1',
      '真实环境会写入系统，只有设置 SAND_ACCEPTANCE_INSTALLABLE=1 才执行',
    );

    await page.goto('/login');
    await waitForMockApi(page);
    await installSetupMock(page, { token: installToken });

    const install = new InstallPage(page);
    await install.open();
    await install.passEnvironment();
    await install.fillInstaller({
      token: installToken,
      adminPassword: adminAccount.password,
    });
    await install.start();

    const login = new LoginPage(page);
    await login.expectVisible();
    await login.login(adminAccount.username, adminAccount.password);

    await page.waitForURL((url) => !url.pathname.includes('/login'));
    await new ShellPage(page).expectShellHealthy();
    await expect(page.getByText('欢迎回来').or(page.getByText('管理员')).first()).toBeVisible();
    assertNoProblems();
  });
});
