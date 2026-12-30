import { PreferencesPage } from '../page-objects/PreferencesPage';
import { apiFetch, loginAsAdmin, watchPageProblems } from '../support/browser';
import { isRealAcceptance } from '../support/env';
import { expect, test } from '../support/test';

test.describe('@core 系统设置闭环', () => {
  test('修改设置保存后重新读取仍生效', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    const preferences = new PreferencesPage(page);
    await preferences.open();

    const control = page.getByRole('switch', { name: '邮件通知' });
    const before = (await control.getAttribute('aria-checked')) === 'true';
    const next = !before;
    await preferences.setEmailNotify(next);
    await preferences.expectEmailNotify(next);

    const saved = await apiFetch(page, '/api/me/preferences');
    expect(saved.status).toBe(200);
    expect((saved.body as { data?: { emailNotify?: boolean } }).data?.emailNotify).toBe(next);

    if (isRealAcceptance) {
      await page.reload();
      await preferences.open();
      await preferences.expectEmailNotify(next);
    }
    assertNoProblems();
  });
});
