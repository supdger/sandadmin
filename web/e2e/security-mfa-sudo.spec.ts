import { expect, test } from '@playwright/test';

import { ADMIN_PASSWORD, loginWithPassword } from './helpers';

test('MFA 绑定弹窗与 sudo 再验证弹窗按真实操作触发', async ({ page }) => {
  await loginWithPassword(page, '/security/mfa');
  await expect(page.getByText('双因素验证').first()).toBeVisible();

  await page.getByRole('button', { name: '绑定双因素' }).click();
  await expect(page.getByText('绑定双因素验证')).toBeVisible();
  await page.getByPlaceholder('请输入 6 位验证码').fill('123456');
  await page.getByRole('button', { name: '确认绑定' }).click();

  await expect(page.getByText('恢复码只显示这一次')).toBeVisible();
  await page.getByRole('button', { name: '我已保存' }).click();
  await expect(page.getByText('已开启').first()).toBeVisible();

  await page.getByRole('button', { name: '重置恢复码' }).click();
  await expect(page.getByText('请再次验证身份')).toBeVisible();
  await page.getByPlaceholder('请输入当前密码').fill(ADMIN_PASSWORD);
  await page.getByPlaceholder('输入验证器验证码或恢复码').fill('123456');
  await page.getByRole('button', { name: '继续验证' }).click();

  await expect(page.getByText('验证通过，正在继续')).toBeVisible();
  await expect(page.getByText('恢复码只显示这一次')).toBeVisible();
  await page.getByRole('button', { name: '我已保存' }).click();
});
