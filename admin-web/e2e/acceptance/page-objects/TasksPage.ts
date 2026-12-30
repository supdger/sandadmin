import { expect, type Page } from '@playwright/test';

import { openClientRoute } from '../support/browser';

export class TasksPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await openClientRoute(this.page, '/system/tasks');
    await expect(this.page.getByText('任务中心').first()).toBeVisible();
  }

  async openFirstDetail(): Promise<void> {
    await this.page.getByRole('button', { name: '详情' }).first().click();
    await expect(this.page.getByText('任务详情')).toBeVisible();
  }

  async expectProgressVisible(): Promise<void> {
    await expect(this.page.locator('.semi-progress').first()).toBeVisible();
  }
}
