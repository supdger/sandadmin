import { expect, test } from '@playwright/test';

import { loginWithPassword } from './helpers';

test('切换组织后清空并重拉查询缓存，新请求带新组织头', async ({ page }) => {
  let menuRequestCount = 0;
  page.on('request', (request) => {
    if (request.url().includes('/api/admin/v1/me/menus')) {
      menuRequestCount += 1;
    }
  });

  await loginWithPassword(page, '/system/user');

  const switcher = page.getByTestId('org-switcher');
  await expect(switcher).toBeVisible();
  await expect(switcher).toContainText('北区分公司');
  const beforeSwitchCount = menuRequestCount;

  const nextMenuRequest = page.waitForRequest(
    (request) =>
      request.url().includes('/api/admin/v1/me/menus') &&
      request.headers()['x-org-id'] === 'org-south',
    { timeout: 10_000 },
  );

  await switcher.locator('.semi-select').click();
  await page.locator('.semi-select-option').filter({ hasText: '南区分公司' }).click();

  await expect(page.getByText('已切换到「南区分公司」')).toBeVisible();
  await expect.poll(() => page.evaluate(() => window.sessionStorage.getItem('sandadmin.current_org_id'))).toBe('org-south');
  await nextMenuRequest;
  expect(menuRequestCount).toBeGreaterThan(beforeSwitchCount);
});
