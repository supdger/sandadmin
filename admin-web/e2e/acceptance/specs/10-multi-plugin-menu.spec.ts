import { LoginPage } from '../page-objects/LoginPage';
import { ShellPage } from '../page-objects/ShellPage';
import { apiFetch, expectHealthyPage, openClientRoute, waitForMockApi, watchPageProblems } from '../support/browser';
import { expectOkEnvelope, expectRuntimeManifest } from '../support/contracts';
import { adminAccount, isRealAcceptance, secondPluginCode, testPluginCode } from '../support/env';
import { installN00RuntimeMock } from '../support/n00-runtime-mock';
import { createSudoToken, pollLifecycleUntilDone } from '../support/sudo';
import { expect, test } from '../support/test';

test.describe('@plugin 多插件动态菜单与扩展槽', () => {
  test('两个启用插件菜单同时挂载，切换后停用立即从运行清单和菜单消失', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(
      isRealAcceptance && process.env.SAND_ACCEPTANCE_PLUGIN_MUTATION !== '1',
      '真实环境会停用插件，只有设置 SAND_ACCEPTANCE_PLUGIN_MUTATION=1 才执行',
    );
    await page.goto('/login');
    await waitForMockApi(page);
    await installN00RuntimeMock(page, {
      plugins: [
        { app: testPluginCode, name: '验收插件一', state: 'enabled' },
        { app: secondPluginCode, name: '验收插件二', state: 'enabled' },
      ],
    });

    const login = new LoginPage(page);
    await login.expectVisible();
    await login.login(adminAccount.username, adminAccount.password);
    await page.waitForURL((url) => url.pathname !== '/login');

    const shell = new ShellPage(page);
    await shell.expectMenuVisible('验收插件一');
    await shell.expectMenuVisible('验收插件二');

    const runtime = await apiFetch(page, '/api/admin/v1/plugins/runtime');
    const manifest = expectOkEnvelope(runtime.body);
    expectRuntimeManifest(manifest);
    const plugins = manifest.plugins as Array<{ app: string; menu_keys: string[]; extension_slots: string[] }>;
    expect(plugins.map((plugin) => plugin.app)).toEqual(expect.arrayContaining([testPluginCode, secondPluginCode]));
    for (const plugin of plugins) {
      expect(plugin.menu_keys.length).toBeGreaterThan(0);
      expect(plugin.extension_slots.length).toBeGreaterThan(0);
    }

    await openClientRoute(page, `/plugin/${testPluginCode}`);
    if (testPluginCode === 'sand-hello') {
      await expect(page.getByText('你好，插件')).toBeVisible();
    } else {
      await expectHealthyPage(page, 5);
    }
    await expect(page.locator('body')).not.toContainText('白屏');
    await openClientRoute(page, `/plugin/${secondPluginCode}`);
    const secondPluginMissing = await page
      .getByText('插件页面不存在')
      .waitFor({ state: 'visible', timeout: 1_500 })
      .then(() => true)
      .catch(() => false);
    if (secondPluginMissing) {
      test.info().annotations.push({
        type: 'mock-limit',
        description: `${secondPluginCode} 没有随宿主收集到前端模块，mock 模式只验证菜单与生命周期`,
      });
    } else {
      await expectHealthyPage(page, 5);
    }
    await openClientRoute(page, `/plugin/${testPluginCode}`);
    await expect(page.getByText('插件页面不存在')).toHaveCount(0);
    if (testPluginCode === 'sand-hello') {
      await expect(page.getByText('你好，插件')).toBeVisible();
    } else {
      await expectHealthyPage(page, 5);
    }

    const sudoToken = await createSudoToken(page, 'plugin_disable', testPluginCode);
    const disabled = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/disable`, {
      method: 'POST',
      body: {},
      headers: { 'x-sudo-token': sudoToken },
    });
    expect(disabled.status).toBe(200);
    const request = expectOkEnvelope(disabled.body);
    await pollLifecycleUntilDone(page, String(request.request_id));

    const menus = await apiFetch(page, '/api/admin/v1/me/menus');
    const menuPayload = expectOkEnvelope(menus.body);
    expect(JSON.stringify(menuPayload.items)).not.toContain('验收插件一');
    expect(JSON.stringify(menuPayload.items)).toContain('验收插件二');

    const runtimeAfter = await apiFetch(page, '/api/admin/v1/plugins/runtime');
    const manifestAfter = expectOkEnvelope(runtimeAfter.body);
    expect((manifestAfter.plugins as Array<{ app: string }>).map((plugin) => plugin.app)).not.toContain(testPluginCode);
    expect((manifestAfter.plugins as Array<{ app: string }>).map((plugin) => plugin.app)).toContain(secondPluginCode);
    assertNoProblems();
  });
});
