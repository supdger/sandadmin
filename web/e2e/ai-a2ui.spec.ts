import { expect, test } from '@playwright/test';

import { loginWithPassword } from './helpers';

test('A2UI 合法卡片可渲染可点，恶意卡片被白名单拦截且不执行脚本', async ({ page }) => {
  await loginWithPassword(page, '/ai/studio');
  await expect(page.getByText('SandAI 工作台').first()).toBeVisible();

  await page.getByPlaceholder('输入消息，Enter 发送，Shift+Enter 换行').fill('帮我处理死信任务');
  await page.getByRole('button', { name: '发送' }).click();

  await expect(page.getByText('要重新排队这条死信吗？')).toBeVisible();
  await page.getByRole('button', { name: '重新排队' }).click();
  await expect(page.getByText('操作已发给 SandAI')).toBeVisible();

  await page.getByPlaceholder('输入消息，Enter 发送，Shift+Enter 换行').fill('[xss]');
  await page.getByRole('button', { name: '发送' }).click();

  await expect(page.getByText('这条交互卡片含有不允许的内容，已被安全拦截')).toBeVisible();
  await expect(page.getByText('<img src=x onerror=window.__a2uiXss=1>')).toBeVisible();
  await expect(page.locator('img[src="x"]')).toHaveCount(0);
  const xssMarker = await page.evaluate(() => (window as unknown as { __a2uiXss?: boolean }).__a2uiXss);
  expect(xssMarker).toBeUndefined();
});
