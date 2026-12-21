import { RolesPage } from '../page-objects/RolesPage';
import { apiFetch, expectHealthyPage, loginAsAdmin, watchPageProblems } from '../support/browser';
import { isRealAcceptance, roleUserId } from '../support/env';
import { expect, test } from '../support/test';

function dataOf<T>(body: unknown): T {
  return (body as { data: T }).data;
}

test.describe('@core 管理员角色与数据范围', () => {
  test('创建编辑角色、保存菜单权限和数据范围后权限版本立即变化', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    test.skip(
      isRealAcceptance && !process.env.SAND_ACCEPTANCE_ROLE_TARGET_USER_ID,
      '真实角色验收必须显式指定 SAND_ACCEPTANCE_ROLE_TARGET_USER_ID',
    );
    await loginAsAdmin(page);
    const roleName = `验收角色${Date.now().toString(36)}`;

    const before = await apiFetch(page, '/api/admin/v1/me/menus');
    const beforeVersion = Number(before.headers['x-authz-version'] ?? '0');

    const created = await apiFetch(page, '/api/admin/v1/roles', {
      method: 'POST',
      body: { name: roleName, remark: 'S14 验收', status: 'enabled' },
    });
    expect(created.status).toBe(201);
    const role = dataOf<{ id: string; name: string }>(created.body);
    expect(role.name).toBe(roleName);

    const renamed = `${roleName}-已编辑`;
    const updated = await apiFetch(page, `/api/admin/v1/roles/${encodeURIComponent(role.id)}`, {
      method: 'PUT',
      body: { name: renamed, remark: 'S14 验收已编辑', status: 'enabled' },
    });
    expect(updated.status).toBe(200);
    expect(dataOf<{ name: string }>(updated.body).name).toBe(renamed);

    const permissions = await apiFetch(page, `/api/admin/v1/roles/${encodeURIComponent(role.id)}/permissions`);
    expect(permissions.status).toBe(200);
    const current = dataOf<{ base_version: number }>(permissions.body);
    const saved = await apiFetch(page, `/api/admin/v1/roles/${encodeURIComponent(role.id)}/permissions`, {
      method: 'PUT',
      body: {
        data_scope: 'dept',
        dept_ids: [],
        permission_codes: ['system:user:index'],
        base_version: current.base_version,
      },
    });
    expect(saved.status).toBe(200);

    const reread = await apiFetch(page, `/api/admin/v1/roles/${encodeURIComponent(role.id)}/permissions`);
    const savedPermissions = dataOf<{
      data_scope: string;
      permission_codes: string[];
      base_version: number;
    }>(reread.body);
    expect(savedPermissions.data_scope).toBe('dept');
    expect(savedPermissions.permission_codes).toContain('system:user:index');
    expect(savedPermissions.base_version).toBeGreaterThan(current.base_version);

    const assigned = await apiFetch(page, `/api/admin/v1/users/${encodeURIComponent(roleUserId)}/roles`, {
      method: 'PUT',
      body: { role_ids: [role.id] },
    });
    expect(assigned.status).toBe(200);
    const after = await apiFetch(page, '/api/admin/v1/me/menus');
    const afterVersion = Number(after.headers['x-authz-version'] ?? '0');
    expect(afterVersion, '分配权限后 X-Authz-Version 必须递增，客户端才能立即刷新权限').toBeGreaterThan(beforeVersion);

    const rolesPage = new RolesPage(page);
    await rolesPage.open();
    await expectHealthyPage(page);
    await expect(page.getByText(renamed).first()).toBeVisible();
    assertNoProblems();
  });
});
