import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const VIEWPORTS = [
  { width: 1440, height: 900 },
  { width: 1280, height: 800 },
] as const;

const PAGES = [
  { path: '/plugin/lvxu/cases', text: '张三与李四民间借贷纠纷' },
  { path: '/plugin/lvxu/knowledge', text: '即时检索测试' },
] as const;

async function loginAsAdmin(page: Page): Promise<void> {
  await page.goto('/login');
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  const result = await page.evaluate(async () => {
    const res = await fetch('/api/admin/v1/auth/login', {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
      body: JSON.stringify({ username: 'admin', password: 'Admin@123456' }),
    });
    const body = (await res.json()) as { code?: string };
    return { status: res.status, code: body.code };
  });
  expect(result).toMatchObject({ status: 200, code: 'OK' });
}

for (const viewport of VIEWPORTS) {
  test(`律序案件与法规案卷库在 ${viewport.width}px 无横向溢出`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await loginAsAdmin(page);

    for (const item of PAGES) {
      const errors: string[] = [];
      const onPageError = (error: Error) => errors.push(error.message);
      page.on('pageerror', onPageError);
      await page.goto(item.path);
      await expect(page.getByText(item.text).first()).toBeVisible({ timeout: 15_000 });
      await expect(page.locator('.semi-spin:not(.semi-spin-hidden)')).toHaveCount(0);

      const size = await page.evaluate(() => ({
        clientWidth: document.documentElement.clientWidth,
        documentWidth: document.documentElement.scrollWidth,
        bodyWidth: document.body.scrollWidth,
        rootTextLength: document.getElementById('root')?.innerText.trim().length ?? 0,
      }));
      expect(size.rootTextLength).toBeGreaterThan(20);
      expect(size.documentWidth).toBeLessThanOrEqual(size.clientWidth);
      expect(size.bodyWidth).toBeLessThanOrEqual(size.clientWidth);
      expect(errors).toEqual([]);
      page.off('pageerror', onPageError);
    }
  });
}
