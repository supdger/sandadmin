import { expect, type Page } from '@playwright/test';

import { openClientRoute } from '../support/browser';

export class PluginsPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await openClientRoute(this.page, '/system/plugins');
    await expect(this.page.getByText('插件管理').first()).toBeVisible();
  }

  async search(keyword: string): Promise<void> {
    await this.page.getByPlaceholder('搜插件名或它能做什么').fill(keyword);
  }

  async expectPlugin(name: string | RegExp): Promise<void> {
    await expect(this.page.getByText(name).first()).toBeVisible();
  }

  async openDetails(name: string | RegExp): Promise<void> {
    const card = this.page.locator('div').filter({ hasText: name }).last();
    await card.getByRole('button', { name: '详情' }).click();
    await expect(this.page.getByText('插件详情')).toBeVisible();
  }

  async clickAction(name: string | RegExp, action: '安装' | '启用' | '停用' | '卸载' | '升级' | '打开'): Promise<void> {
    const card = this.page.locator('div').filter({ hasText: name }).last();
    await card.getByRole('button', { name: action }).first().click();
  }

  async confirmUninstall(purge = false): Promise<void> {
    await expect(this.page.getByText(/数据默认保留|卸载后.*数据/)).toBeVisible();
    if (purge) {
      await this.page.getByText(/同时删除这个插件的所有数据/).click();
    }
    await this.page.getByRole('button', { name: purge ? '卸载并删除数据' : '卸载' }).click();
  }
}
