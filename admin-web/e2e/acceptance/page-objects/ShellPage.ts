import { expect, type Page } from '@playwright/test';

export class ShellPage {
  constructor(private readonly page: Page) {}

  async expectMenuVisible(name: string | RegExp): Promise<void> {
    await expect(this.page.getByRole('link', { name }).or(this.page.getByText(name).first()).first()).toBeVisible();
  }

  async expectMenuHidden(name: string | RegExp): Promise<void> {
    await expect(this.page.getByRole('link', { name })).toHaveCount(0);
  }

  async openUserMenu(nickname = '管理员'): Promise<void> {
    await this.page.locator('div[role="button"]').filter({ hasText: nickname }).first().click();
  }

  async logout(nickname = '管理员'): Promise<void> {
    await this.openUserMenu(nickname);
    await this.page.getByText('退出登录', { exact: true }).click();
    await this.page.waitForURL('**/login**');
  }

  async expectShellHealthy(): Promise<void> {
    await expect(this.page.locator('#root > *').first()).toBeVisible();
    await expect(this.page.locator('body')).not.toContainText('TypeError');
    await expect(this.page.locator('body')).not.toContainText('undefined is not');
  }
}
