import { expect, type Page } from '@playwright/test';

import { openClientRoute } from '../support/browser';

export class FilesPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await openClientRoute(this.page, '/data/file');
    await expect(this.page.getByText('文件管理').first()).toBeVisible();
  }

  async uploadFile(name: string, mimeType: string, content: string | Buffer): Promise<void> {
    await this.page.locator('input[type="file"]').setInputFiles({ name, mimeType, buffer: Buffer.from(content) });
  }

  async expectUploadDone(name: string): Promise<void> {
    await expect(this.page.getByText(name).first()).toBeVisible();
    await expect(this.page.getByText('已完成').first()).toBeVisible();
  }

  async expectUploadFailed(name: string): Promise<void> {
    await expect(this.page.getByText(name).first()).toBeVisible();
    await expect(this.page.getByText('失败').first()).toBeVisible();
  }

  async downloadFirstVisibleFile(): Promise<void> {
    await this.page.getByRole('button', { name: '下载' }).first().click();
  }
}
