import { expect, type Page } from '@playwright/test';

import { openClientRoute } from '../support/browser';

export class PreferencesPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await openClientRoute(this.page, '/preferences');
    await expect(this.page.getByText('偏好设置').first()).toBeVisible();
  }

  async setEmailNotify(enabled: boolean): Promise<void> {
    const switchControl = this.page.getByRole('switch', { name: '邮件通知' });
    const checked = (await switchControl.getAttribute('aria-checked')) === 'true';
    if (checked !== enabled) {
      await switchControl.click();
    }
    await expect(this.page.getByText('偏好已保存')).toBeVisible();
  }

  async expectEmailNotify(enabled: boolean): Promise<void> {
    await expect(this.page.getByRole('switch', { name: '邮件通知' })).toHaveAttribute('aria-checked', String(enabled));
  }
}
