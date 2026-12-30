import { expect, type Page } from '@playwright/test';

import { openClientRoute } from '../support/browser';

export class InstallPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await openClientRoute(this.page, '/install');
    await expect(this.page.getByText('安装向导')).toBeVisible();
  }

  async passEnvironment(): Promise<void> {
    await expect(this.page.getByText('环境都就绪了，可以继续。')).toBeVisible({ timeout: 15_000 });
    await this.page.getByRole('button', { name: '下一步' }).click();
  }

  async fillInstaller(input: {
    token: string;
    databasePassword?: string;
    adminPassword: string;
    phone?: string;
    nickname?: string;
  }): Promise<void> {
    await this.page.getByPlaceholder('从启动终端或 server/runtime/setup.token 复制').fill(input.token);
    await this.page.getByPlaceholder('输入数据库密码').fill(input.databasePassword ?? '');
    await this.page.getByRole('button', { name: '测试连接' }).click();
    await expect(this.page.getByText(/连接成功：/)).toBeVisible({ timeout: 15_000 });
    await this.page.getByPlaceholder('11 位手机号').fill(input.phone ?? '13800000000');
    await this.page.getByPlaceholder('比如 系统管理员').fill(input.nickname ?? '系统管理员');
    await this.page.getByPlaceholder('至少 12 位，含字母和数字').fill(input.adminPassword);
    await this.page.getByPlaceholder('请再输入一次密码').fill(input.adminPassword);
    await this.page.getByRole('button', { name: '下一步' }).click();
  }

  async start(): Promise<void> {
    await expect(this.page.getByText('请确认信息，点击开始安装后请不要关闭页面。')).toBeVisible();
    await this.page.getByRole('button', { name: '开始安装' }).click();
  }
}
