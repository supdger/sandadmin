import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

export const TOKEN_KEY = 'sandadmin.token';
export const ADMIN_USERNAME = 'admin';
export const ADMIN_PASSWORD = 'Admin@123456';

/** 逐条关掉重要公告弹窗；这是壳层真实交互，不关会遮住后续所有真点操作。 */
export async function dismissAnnouncementPopups(page: Page): Promise<void> {
  const gotIt = page.getByRole('button', { name: '知道了' });
  const firstVisible = await gotIt.first()
    .waitFor({ state: 'visible', timeout: 1_000 })
    .then(() => true)
    .catch(() => false);
  if (!firstVisible) {
    await expect(gotIt).toHaveCount(0);
    return;
  }
  for (let index = 0; index < 5; index += 1) {
    const visible = await gotIt.first().isVisible().catch(() => false);
    if (!visible) {
      break;
    }
    const modalText = await page.locator('.semi-modal-wrap').last().innerText().catch(() => '');
    const counter = /(\d+)\s*\/\s*(\d+)/.exec(modalText);
    const isLast = counter === null || counter[1] === counter[2];
    const readResponse = page
      .waitForResponse((response) => response.url().includes('/api/admin/v1/announcements/') && response.url().endsWith('/read'), { timeout: 5_000 })
      .catch(() => null);
    const popupRefresh = isLast
      ? null
      : page
          .waitForResponse((response) => response.url().includes('/api/admin/v1/me/announcements/popup'), { timeout: 5_000 })
          .catch(() => null);
    await gotIt.first().click({ timeout: 1_000 }).catch(() => null);
    await readResponse;
    await popupRefresh;
    await page.waitForFunction(
      (previousText) => {
        const visibleModals = Array.from(document.querySelectorAll('.semi-modal-wrap'))
          .filter((element) => element.getClientRects().length > 0);
        if (visibleModals.length === 0) {
          return true;
        }
        return visibleModals[visibleModals.length - 1].textContent !== previousText;
      },
      modalText,
      { timeout: 5_000 },
    ).catch(() => null);
  }
  await expect(gotIt).toHaveCount(0);
}

/** 走真实登录表单，不注入令牌、不直接调登录接口。 */
export async function loginWithPassword(page: Page, redirect = '/'): Promise<void> {
  await page.goto(`/security/login?redirect=${encodeURIComponent(redirect)}`);
  await page.getByPlaceholder('请输入用户名').fill(ADMIN_USERNAME);
  await page.getByPlaceholder('请输入密码').fill(ADMIN_PASSWORD);
  const popupResponse = page
    .waitForResponse((response) => response.url().includes('/api/admin/v1/me/announcements/popup'), { timeout: 10_000 });
  await page.getByRole('button', { name: '登录' }).click();
  await page.waitForURL((url) => url.pathname === redirect, { timeout: 15_000 });
  await expect(page.locator('#root')).not.toBeEmpty();
  const popupPayload = await (await popupResponse).json() as { data?: { items?: unknown[] } };
  if ((popupPayload.data?.items?.length ?? 0) === 0) {
    return;
  }
  await expect(page.getByRole('button', { name: '知道了' }).first()).toBeVisible();
  await dismissAnnouncementPopups(page);
}

/** 只用于权限视角夹具；登录正确性本身由 loginWithPassword 真点覆盖。 */
export async function seedToken(page: Page, token: string): Promise<void> {
  await page.addInitScript(
    ([key, value]) => window.localStorage.setItem(key, value),
    [TOKEN_KEY, token],
  );
}
