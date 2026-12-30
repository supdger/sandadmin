import { expect, type Page } from '@playwright/test';

import { openClientRoute } from '../support/browser';

export class RolesPage {
  constructor(private readonly page: Page) {}

  async open(): Promise<void> {
    await openClientRoute(this.page, '/system/role');
    await expect(this.page.getByText('角色管理').first()).toBeVisible();
  }

  async createRoleAndEditPermissions(name: string): Promise<void> {
    await this.page.getByRole('button', { name: '添加角色' }).click();
    await this.page.getByPlaceholder('例如“财务”“部门主管”').fill(name);
    await this.page.getByRole('button', { name: '保存并设置权限' }).click();
    await expect(this.page.getByText('能用哪些功能')).toBeVisible();
  }

  async chooseDataScope(label: string): Promise<void> {
    await this.page.getByText(label, { exact: true }).click();
  }

  async selectPermission(label: string): Promise<void> {
    await this.page.getByRole('checkbox', { name: label }).check();
  }

  async savePermissions(): Promise<void> {
    await this.page.getByRole('button', { name: '保存' }).click();
    await expect(this.page.getByText(/已保存.*权限/)).toBeVisible();
  }
}
