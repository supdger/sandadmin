import { expect, test } from '@playwright/test';

import { loginWithPassword } from './helpers';

test('任务列表筛选、日志查看与死信重新排队是真点操作流', async ({ page }) => {
  await loginWithPassword(page, '/ops/task-center');
  await expect(page.getByText('任务队列与定时调度').first()).toBeVisible();

  await page.getByPlaceholder('任务类型').fill('config.import');
  await expect(page.getByText('config.import')).toBeVisible();
  await expect(page.getByText('user.export')).toHaveCount(0);
  await expect(page.getByText('第 18 行配置值格式不正确').first()).toBeVisible();

  await page.getByRole('button', { name: '执行日志' }).click();
  await expect(page.getByText('开始导入配置')).toBeVisible();
  await page.locator('.semi-sidesheet-close').click();

  await page.getByRole('button', { name: '重新排队' }).click();
  const confirm = page.locator('.semi-modal').filter({ hasText: '重新排队这条死信？' });
  await expect(confirm).toBeVisible();
  await confirm.getByRole('button', { name: 'confirm' }).click();

  await expect(page.getByText('已重新排队')).toBeVisible();
  const row = page.locator('tr').filter({ hasText: 'config.import' });
  await expect(row).toContainText('排队中');
  await expect(row).not.toContainText('死信');
});

test('配置导出可生成并出现在列表中', async ({ page }) => {
  await loginWithPassword(page, '/ops/config-transfer');
  await expect(page.getByText('配置与字典导入导出').first()).toBeVisible();

  await page.getByRole('button', { name: '生成导出文件' }).click();
  await expect(page.getByText('导出任务已生成')).toBeVisible();
  await expect(page.getByText('sandadmin-transfer.json').first()).toBeVisible();
});
