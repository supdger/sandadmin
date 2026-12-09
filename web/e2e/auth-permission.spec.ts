import { expect, test } from '@playwright/test';

import { ADMIN_PASSWORD, ADMIN_USERNAME, dismissAnnouncementPopups, seedToken } from './helpers';

test('未登录访问被拦回登录页，真实表单登录后回到目标页', async ({ page }) => {
  await page.goto('/system/user');
  await page.waitForURL((url) => url.pathname === '/login', { timeout: 15_000 });
  expect(page.url()).toContain(`redirect=${encodeURIComponent('/system/user')}`);

  // 开发登录页默认展示一键进入；点“用其他账号登录”后才出现真实账号表单。
  await page.getByRole('button', { name: '用其他账号登录' }).click();
  await page.getByPlaceholder('请输入用户名').fill(ADMIN_USERNAME);
  await page.getByPlaceholder('请输入密码').fill(ADMIN_PASSWORD);
  await page.getByRole('button', { name: '登录' }).click();

  await page.waitForURL((url) => url.pathname === '/system/user', { timeout: 15_000 });
  await expect(page.getByText('用户管理').first()).toBeVisible();
  await expect(page.getByText('沙盒网络').first()).toBeVisible();
});

test('无权限用户直达受保护路由会看到 403，不白屏', async ({ page }) => {
  await seedToken(page, 'mock-guest-token');
  await page.goto('/system/user');

  await page.waitForURL((url) => url.pathname === '/403', { timeout: 15_000 });
  await expect(page.getByText('没有权限').first()).toBeVisible();
  await expect(page.getByText('用户管理')).toHaveCount(0);
});

test('只读用户可查看角色成员，但看不到成员变更按钮', async ({ page }) => {
  await seedToken(page, 'mock-viewer-token');
  await page.goto('/system/role/role-ops/members');
  await dismissAnnouncementPopups(page);

  await expect(page.getByText('角色成员：运营专员').first()).toBeVisible();
  await expect(page.getByText('没有权限')).toHaveCount(0);
  await expect(page.getByText('添加成员')).toHaveCount(0);
  await expect(page.getByRole('button', { name: '加入角色' })).toHaveCount(0);
  await expect(page.getByRole('button', { name: '移除' })).toHaveCount(0);
});
