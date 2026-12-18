import { expect, test } from '@playwright/test';

import { AUDIT_SIZES, BrowserAudit, expectNoBrowserProblems, loginAsAdmin, visiblePageProblems } from './audit-helpers';

async function installLogin503(page: import('@playwright/test').Page): Promise<void> {
  await page.evaluate(async () => {
    const source = await (await fetch('/src/mocks/handlers/auth.ts')).text();
    const mswPath = /from "(\/node_modules\/\.vite\/deps\/msw\.js\?v=[^"]+)"/.exec(source)?.[1];
    if (!mswPath) {
      throw new Error('找不到 MSW 模块地址');
    }
    const msw = (await import(mswPath)) as typeof import('msw');
    const { worker } = await import('/src/mocks/browser.ts');
    worker.use(
      msw.http.post('*/api/admin/v1/auth/login', () =>
        msw.HttpResponse.json(
          {
            code: 'DATABASE_UNAVAILABLE',
            message: '数据库连接失败，请稍后再试',
            request_id: 'e2e-login-503',
          },
          { status: 503 },
        ),
      ),
    );
  });
}

async function resetLoginMock(page: import('@playwright/test').Page): Promise<void> {
  await page.evaluate(async () => {
    const { worker } = await import('/src/mocks/browser.ts');
    worker.restoreHandlers();
  });
}

for (const size of AUDIT_SIZES) {
  test(`登录页可用、401 与 503 中文异常态 ${size.width}x${size.height}`, async ({ page }) => {
    await page.setViewportSize(size);
    const audit = new BrowserAudit(page);
    audit.start();
    try {
      await page.goto('/login', { waitUntil: 'domcontentloaded' });
      const username = page.getByPlaceholder('请输入用户名');
      const password = page.getByPlaceholder('请输入密码');
      const submit = page.getByRole('button', { name: '登录' });
      await expect(username).toBeVisible();
      await expect(password).toBeVisible();
      await expect(submit).toBeEnabled();
      await expect(username).toBeEditable();
      await expect(password).toBeEditable();
      expect(await visiblePageProblems(page), '登录页本身必须完整渲染').toEqual([]);

      await username.fill('admin');
      await password.fill('wrong-password');
      await submit.click();
      await expect(page.getByText('用户名或密码不正确')).toBeVisible();
      await expect(submit).toBeEnabled();
      await expect(page).toHaveURL(/\/login/);

      await installLogin503(page);
      await password.fill('Admin@123456');
      await submit.click();
      await expect(page.getByText('数据库连接失败，请稍后再试')).toBeVisible();
      await expect(submit).toBeEnabled();
      await expect(page).toHaveURL(/\/login/);
      await resetLoginMock(page);

      audit.reset();
      await loginAsAdmin(page);
      await expect(page.getByText('这里是每天先看的地方')).toBeVisible();
      await expectNoBrowserProblems(page, audit);
    } finally {
      await resetLoginMock(page).catch(() => undefined);
      audit.stop();
    }
  });
}
