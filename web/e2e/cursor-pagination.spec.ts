import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

async function login(page: Page): Promise<void> {
  await page.goto('/login');
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await page.evaluate((value) => window.localStorage.setItem('sandadmin.token', value), 'mock-viewer-token');
}

for (const width of [390, 768]) {
  test(`消息游标分页真实界面 ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await login(page);
    const popupResponse = page.waitForResponse((response) => response.url().includes('/me/announcements/popup'));
    await page.goto('/notifications');
    await popupResponse;
    const dialogConfirm = page.getByRole('button', { name: '知道了' });
    await dialogConfirm.waitFor({ state: 'visible', timeout: 2_000 }).catch(() => undefined);
    for (let i = 0; i < 4 && await dialogConfirm.isVisible().catch(() => false); i += 1) {
      const readResponse = page.waitForResponse((response) =>
        /\/announcements\/[^/]+\/read/.test(response.url()) && response.request().method() === 'POST',
      );
      await dialogConfirm.click();
      expect((await readResponse).status()).toBe(200);
      await page.waitForTimeout(300);
    }
    await expect(page.locator('.semi-modal-wrap')).toHaveCount(0);
    await expect(page.getByRole('button', { name: '首页' })).toBeVisible();
    await expect(page.getByRole('button', { name: '上一页' })).toBeVisible();
    await expect(page.getByRole('button', { name: '下一页' })).toBeVisible();
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow, `${width}px 不应出现横向溢出`).toBeLessThanOrEqual(1);
    const before = await page.locator('#root').innerText();
    const nextResponse = page.waitForResponse((response) =>
      response.url().includes('/notifications?') && response.url().includes('cursor=mock-cursor-2'),
    );
    await page.getByRole('button', { name: '下一页' }).click();
    expect((await nextResponse).status()).toBe(200);
    await expect(page.getByRole('button', { name: '上一页' })).toBeEnabled();
    const after = await page.locator('#root').innerText();
    expect(after).not.toBe(before);
  });
}
