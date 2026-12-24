import {
  apiFetch,
  enterAsLimitedUser,
  installNetworkFailureMock,
  installStaticMockResponses,
  loginAsAdmin,
  openClientRoute,
  watchPageProblems,
} from '../support/browser';
import { expectErrorEnvelope, expectOkEnvelope } from '../support/contracts';
import { guestAccount, isRealAcceptance, missingRealAccount, testPluginCode } from '../support/env';
import { installN00RuntimeMock } from '../support/n00-runtime-mock';
import { createSudoToken } from '../support/sudo';
import { expect, test } from '../support/test';

async function expectReadableFailure(page: import('@playwright/test').Page, text: string | RegExp): Promise<void> {
  await expect(page.getByText(text).first()).toBeVisible();
  await expect(page.getByRole('button', { name: '重试' })).toBeVisible();
  const body = await page.locator('body').innerText();
  expect(body).not.toContain('TypeError');
  expect(body).not.toContain('at Object.');
  expect(body).not.toContain('undefined is not a function');
}

test.describe('@core 已知错误的用户自恢复路径', () => {
  test('接口 500 时页面给出可理解说明和重试入口，不显示裸堆栈', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    const errorBody = {
      code: 'INTERNAL_ERROR',
      message: '系统出了点问题，请稍后再试',
      request_id: 'acceptance-500',
    };
    if (isRealAcceptance) {
      await page.route('**/api/admin/v1/users', (route) =>
        route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify(errorBody) }),
      );
    } else {
      await installStaticMockResponses(page, [
        {
          method: 'get',
          path: '/api/admin/v1/users',
          status: 500,
          body: errorBody,
        },
      ]);
    }
    await openClientRoute(page, '/system/user');
    await expectReadableFailure(page, /系统出了点问题|服务暂时出了点状况/);
    assertNoProblems();
  });

  test('网络断开时页面提示检查网络并保留重试入口', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    if (isRealAcceptance) {
      await page.route('**/api/admin/v1/users', (route) => route.abort());
    } else {
      await installNetworkFailureMock(page, 'get', '/api/admin/v1/users');
    }
    await openClientRoute(page, '/system/user');
    await expectReadableFailure(page, '网络好像断了，请检查网络后再试');
    assertNoProblems();
  });

  test('接口 403 和越权页面都给出开通权限引导', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(missingRealAccount(guestAccount), '真实越权验收需要 SAND_ACCEPTANCE_GUEST_PASSWORD');
    await enterAsLimitedUser(page, guestAccount);
    await openClientRoute(page, '/system/user');
    await expect(page.getByText('没有权限')).toBeVisible();
    await expect(page.getByText(/联系管理员开通/)).toBeVisible();
    const denied = await apiFetch(page, '/api/admin/v1/users', { method: 'POST', body: {} });
    expect(denied.status).toBe(403);
    expectErrorEnvelope(denied.body, 'PERMISSION_DENIED');
    assertNoProblems();
  });

  test('插件页面缺失或装配异常时给出恢复引导，不卡死', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(
      isRealAcceptance && process.env.SAND_ACCEPTANCE_BROKEN_PLUGIN !== '1',
      '真实环境需要先把验收插件置于文件缺失状态，并设置 SAND_ACCEPTANCE_BROKEN_PLUGIN=1',
    );
    await loginAsAdmin(page);
    await installN00RuntimeMock(page, {
      plugins: [{ app: testPluginCode, name: '异常插件', state: 'broken', derived_state: 'files_missing', missingFiles: true }],
    });

    await openClientRoute(page, '/plugin/ghost-plugin');
    await expect(page.getByText(/插件页面不存在|插件未安装/).first()).toBeVisible();
    await expect(page.getByRole('button', { name: '返回首页' })).toBeVisible();
    const body = await page.locator('body').innerText();
    expect(body).not.toContain('TypeError');
    expect(body).not.toContain('at Object.');

    const sudoToken = await createSudoToken(page, 'plugin_enable', testPluginCode);
    const blocked = await apiFetch(page, `/api/admin/v1/plugins/${testPluginCode}/enable`, {
      method: 'POST',
      body: {},
      headers: { 'x-sudo-token': sudoToken },
    });
    expect(blocked.status).toBe(409);
    const error = expectErrorEnvelope(blocked.body, 'PLUGIN_RECOVERY_REQUIRED');
    expect(String(error.message)).toContain('恢复');

    const runtime = await apiFetch(page, '/api/admin/v1/plugins/runtime');
    expect(runtime.status).toBe(200);
    expectOkEnvelope(runtime.body);
    assertNoProblems();
  });
});
