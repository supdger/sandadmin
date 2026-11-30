import { expect, test } from '@playwright/test';

// 系统设置（第 11 项）最小冒烟：直接地址打开、改名称保存、刷新后仍在；
// 非外观标签没有可保存控件。页面不挂菜单，不走 menu-smoke 的菜单树遍历。

test('系统设置直接地址可打开，外观保存后刷新仍在', async ({ page }) => {
  test.setTimeout(120_000);
  await page.goto('/login?dev=1&redirect=%2Fsystem%2Fsettings');
  await expect(page.getByText('系统设置').first()).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText('外观与基础信息').first()).toBeVisible();

  const nameInput = page.getByPlaceholder('请输入系统名称');
  await expect(nameInput).toBeVisible();
  await nameInput.fill('冒烟验收后台');
  await page.getByRole('button', { name: '保存当前设置' }).click();
  await expect(page.getByText('设置已保存')).toBeVisible({ timeout: 10_000 });

  await page.reload();
  await expect(page.getByPlaceholder('请输入系统名称')).toHaveValue('冒烟验收后台', { timeout: 15_000 });
});

test('登录与密码策略标签只有说明，没有可填写控件', async ({ page }) => {
  await page.goto('/login?dev=1&redirect=%2Fsystem%2Fsettings%3Ftab%3Dsecurity');
  await expect(page.getByText('登录与密码策略本批暂不提供')).toBeVisible({ timeout: 15_000 });
  const panel = page.getByRole('tabpanel');
  await expect(panel.locator('input')).toHaveCount(0);
  await expect(panel.locator('button')).toHaveCount(0);
  await expect(page.getByRole('button', { name: '保存当前设置' })).toBeDisabled();
});
