import { ShellPage } from '../page-objects/ShellPage';
import { apiFetch, enterAsLimitedUser, expectHealthyPage, watchPageProblems } from '../support/browser';
import { missingRealAccount, viewerAccount } from '../support/env';
import { expect, test } from '../support/test';

test.describe('@core 普通用户权限隔离', () => {
  test('只读用户只见授权菜单和按钮，越权路由与接口都被拦截', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(missingRealAccount(viewerAccount), '真实权限验收需要 SAND_ACCEPTANCE_VIEWER_PASSWORD');
    await enterAsLimitedUser(page, viewerAccount);
    await expectHealthyPage(page);

    const shell = new ShellPage(page);
    await page.getByText('组织与用户', { exact: true }).click();
    await shell.expectMenuVisible('用户管理');
    await page.getByText('系统设置', { exact: true }).click();
    await shell.expectMenuVisible('任务中心');
    await shell.expectMenuHidden('插件管理');

    await page.goto('/system/role');
    await expectHealthyPage(page);
    await expect(page.getByRole('button', { name: '添加角色' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: '编辑' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: '删除' })).toHaveCount(0);

    await page.goto('/system/plugins');
    await page.waitForURL('**/403');
    await expect(page.getByText('没有权限')).toBeVisible();
    await expect(page.getByText('返回首页')).toBeVisible();

    const denied = await apiFetch(page, '/api/admin/v1/roles', {
      method: 'POST',
      body: { name: '越权角色', status: 'enabled' },
    });
    expect(denied.status).toBe(403);
    expect((denied.body as { code?: string }).code).toBe('PERMISSION_DENIED');
    expect((denied.body as { message?: string }).message).toBeTruthy();
    assertNoProblems();
  });
});
