import { PluginsPage } from '../page-objects/PluginsPage';
import { apiFetch, expectHealthyPage, loginAsAdmin, watchPageProblems } from '../support/browser';
import { expectErrorEnvelope, expectLifecycleRecord, expectOkEnvelope, expectRuntimeManifest } from '../support/contracts';
import { isRealAcceptance, testPluginCode } from '../support/env';
import { installN00RuntimeMock } from '../support/n00-runtime-mock';
import { createSudoToken, pollLifecycleUntilDone } from '../support/sudo';
import { expect, test } from '../support/test';

async function installRuntime(page: import('@playwright/test').Page): Promise<void> {
  await installN00RuntimeMock(page, {
    plugins: [
      { app: testPluginCode, name: '验收插件', state: 'disabled' },
      { app: 'sand-bad-db', name: '数据库不兼容插件', state: 'disabled', incompatibleDatabase: true },
      { app: 'sand-needs-base', name: '缺依赖插件', state: 'disabled', missingDependency: true },
      { app: 'sand-lost-files', name: '文件缺失插件', state: 'broken', derived_state: 'files_missing', missingFiles: true },
    ],
  });
}

test.describe('@plugin 插件市场、安装、启停与重装', () => {
  test('浏览插件市场并打开插件详情', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    const plugins = new PluginsPage(page);
    await plugins.open();
    await expectHealthyPage(page);
    await expect(page.getByText('全部插件')).toBeVisible();
    await expect(page.getByPlaceholder('搜插件名或它能做什么')).toBeVisible();
    await expect(page.locator('[data-testid^="plugin-card-"]').first()).toBeVisible();
    await page.locator('[data-testid^="plugin-card-"]').first().click();
    await expect(page.getByText('插件详情')).toBeVisible();
    await expect(page.getByText(/装好后会多出这些菜单|版本/).first()).toBeVisible();
    assertNoProblems();
  });

  test('N00 启停卸载重装需要二次验证，数据库依赖与保留数据红线清晰', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(
      isRealAcceptance && process.env.SAND_ACCEPTANCE_PLUGIN_MUTATION !== '1',
      '真实环境会启停、卸载并重装插件，只有设置 SAND_ACCEPTANCE_PLUGIN_MUTATION=1 才执行',
    );
    await loginAsAdmin(page);
    await installRuntime(page);

    const initial = await apiFetch(page, '/api/admin/v1/plugins/runtime');
    expect(initial.status).toBe(200);
    expectRuntimeManifest(expectOkEnvelope(initial.body));

    const withoutSudo = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/enable`, { method: 'POST', body: {} });
    expect(withoutSudo.status).toBe(403);
    expectErrorEnvelope(withoutSudo.body, 'SUDO_REQUIRED');

    const enableToken = await createSudoToken(page, 'plugin_enable', testPluginCode);
    const enabled = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/enable`, {
      method: 'POST',
      body: {},
      headers: { 'x-sudo-token': enableToken },
    });
    expect(enabled.status).toBe(200);
    const enableRequest = expectOkEnvelope(enabled.body);
    expectLifecycleRecord(enableRequest, 'enable');
    const enableDone = await pollLifecycleUntilDone(page, String(enableRequest.request_id));
    expect(enableDone.status).toBe('succeeded');

    const runtimeAfterEnable = await apiFetch(page, '/api/admin/v1/plugins/runtime');
    const manifestAfterEnable = expectOkEnvelope(runtimeAfterEnable.body);
    expectRuntimeManifest(manifestAfterEnable);
    expect((manifestAfterEnable.plugins as Array<{ app: string }>).map((plugin) => plugin.app)).toContain(testPluginCode);

    const reused = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/disable`, {
      method: 'POST',
      body: {},
      headers: { 'x-sudo-token': enableToken },
    });
    expect(reused.status).toBe(403);
    expectErrorEnvelope(reused.body, 'SUDO_CHALLENGE_CONSUMED');

    const disableToken = await createSudoToken(page, 'plugin_disable', testPluginCode);
    const disabled = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/disable`, {
      method: 'POST',
      body: {},
      headers: { 'x-sudo-token': disableToken },
    });
    expect(disabled.status).toBe(200);
    const disableRequest = expectOkEnvelope(disabled.body);
    expectLifecycleRecord(disableRequest, 'disable');
    await pollLifecycleUntilDone(page, String(disableRequest.request_id));

    for (const [pluginCode, errorCode, expectedText] of [
      ['sand-bad-db', 'PLUGIN_DB_INCOMPATIBLE', '数据库'],
      ['sand-needs-base', 'PLUGIN_DEPENDENCY_MISSING', '依赖'],
      ['sand-lost-files', 'PLUGIN_RECOVERY_REQUIRED', '恢复'],
    ] as const) {
      const token = await createSudoToken(page, 'plugin_enable', pluginCode);
      const blocked = await apiFetch(page, `/api/admin/v1/plugins/${pluginCode}/enable`, {
        method: 'POST',
        body: {},
        headers: { 'x-sudo-token': token },
      });
      expect([409, 422]).toContain(blocked.status);
      const error = expectErrorEnvelope(blocked.body, errorCode);
      expect(String(error.message)).toContain(expectedText);
    }

    const purge = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/uninstall`, {
      method: 'POST',
      body: { purge_data: true },
    });
    expect(purge.status).toBe(422);
    const purgeError = expectErrorEnvelope(purge.body, 'PLUGIN_PURGE_FORBIDDEN');
    expect(String(purgeError.message)).toContain('保留业务数据');
    expect(String(purgeError.message)).toContain('离线维护');

    const uninstallToken = await createSudoToken(page, 'plugin_uninstall', testPluginCode);
    const uninstalled = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/uninstall`, {
      method: 'POST',
      body: { purge_data: false },
      headers: { 'x-sudo-token': uninstallToken },
    });
    expect(uninstalled.status).toBe(200);
    const uninstallRequest = expectOkEnvelope(uninstalled.body);
    expectLifecycleRecord(uninstallRequest, 'uninstall');
    await pollLifecycleUntilDone(page, String(uninstallRequest.request_id));

    const installToken = await createSudoToken(page, 'plugin_install', testPluginCode);
    const reinstalled = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/install`, {
      method: 'POST',
      body: {},
      headers: { 'x-sudo-token': installToken },
    });
    expect(reinstalled.status).toBe(200);
    const reinstallRequest = expectOkEnvelope(reinstalled.body);
    expectLifecycleRecord(reinstallRequest, 'install');
    const reinstallDone = await pollLifecycleUntilDone(page, String(reinstallRequest.request_id));
    expect(reinstallDone.status).toBe('succeeded');

    if (isRealAcceptance) {
      const finalRuntime = await apiFetch(page, '/api/admin/v1/plugins/runtime');
      expectRuntimeManifest(expectOkEnvelope(finalRuntime.body));
    }
    assertNoProblems();
  });
});
