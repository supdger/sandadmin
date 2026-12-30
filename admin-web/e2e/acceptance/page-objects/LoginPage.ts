import { expect, type Page } from '@playwright/test';

export class LoginPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await this.page.goto('/login');
    await this.expectVisible();
  }

  async expectVisible(): Promise<void> {
    await expect(this.page.getByPlaceholder('请输入用户名')).toBeVisible();
    await expect(this.page.getByPlaceholder('请输入密码')).toBeVisible();
  }

  async login(username: string, password: string): Promise<void> {
    await this.page.getByPlaceholder('请输入用户名').fill(username);
    await this.page.getByPlaceholder('请输入密码').fill(password);
    await this.page.getByRole('button', { name: '登录' }).click();
  }
}
