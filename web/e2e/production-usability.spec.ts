import { expect, test } from '@playwright/test';

import { loginWithPassword } from './helpers';

async function openAsAdmin(page: import('@playwright/test').Page, path: string): Promise<void> {
  await loginWithPassword(page, path);
}

test('工作台首屏能看到系统运行状态，并能直达任务中心', async ({ page }) => {
  await openAsAdmin(page, '/');

  await expect(page.getByText('系统运行状态').first()).toBeVisible();
  await expect(page.getByText('基础服务').first()).toBeVisible();
  await expect(page.getByText('后台任务').first()).toBeVisible();
  await expect(page.getByText('死信').first()).toBeVisible();

  await page.getByRole('button', { name: '去处理任务' }).click();
  await page.waitForURL((url) => url.pathname === '/ops/task-center');
  await expect(page.getByText('任务队列与定时调度').first()).toBeVisible();
});

test('用户管理能真实新增、编辑、停用和删除用户', async ({ page }) => {
  test.setTimeout(90_000);
  await openAsAdmin(page, '/system/user');
  await expect(page.getByText('用户管理').first()).toBeVisible();

  const suffix = Date.now().toString().slice(-6);
  const nickname = `真点用户${suffix}`;
  const editedName = `${nickname}改`;
  const phone = `139${suffix}001`.slice(0, 11).padEnd(11, '0');

  await page.getByRole('button', { name: '添加用户' }).click();
  const sheet = page.locator('.semi-sidesheet').last();
  await expect(sheet.getByText('添加用户')).toBeVisible();
  await sheet.getByRole('textbox', { name: '姓名*' }).fill(nickname);
  await sheet.getByRole('textbox', { name: '手机号*' }).fill(phone);

  await sheet.getByRole('combobox', { name: '部门*' }).click();
  await page.getByRole('treeitem', { name: '沙盒网络' }).first().click();
  await sheet.getByRole('combobox', { name: '角色' }).click();
  await page.getByRole('option', { name: /运营专员/ }).first().click();
  await page.keyboard.press('Escape');
  await sheet.getByRole('textbox', { name: '临时密码*' }).fill('Test@123456');
  await sheet.getByRole('button', { name: '创建' }).click();

  await expect(page.getByText(`已添加「${nickname}」`).first()).toBeVisible();
  await page.getByPlaceholder('搜姓名、手机或登录账号').fill(nickname);
  await expect(page.getByText(nickname).first()).toBeVisible();

  const row = page.getByRole('row', { name: new RegExp(nickname) });
  await row.getByRole('button', { name: '编辑' }).click();
  const editSheet = page.locator('.semi-sidesheet').last();
  await expect(editSheet.getByText('编辑用户')).toBeVisible();
  const nameInput = editSheet.getByRole('textbox', { name: '姓名*' });
  await nameInput.fill(editedName);
  await editSheet.getByRole('button', { name: '保存' }).click();
  await expect(page.getByText(`已保存「${editedName}」`).first()).toBeVisible();

  const editedRow = page.getByRole('row', { name: new RegExp(editedName) });
  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('停用', { exact: true }).click();
  const disableDialog = page.getByRole('dialog').last();
  await disableDialog.getByText('停用', { exact: true }).click();
  await expect(page.getByText(`已停用「${editedName}」`).first()).toBeVisible();

  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('删除', { exact: true }).click();
  const deleteDialog = page.getByRole('dialog').last();
  await deleteDialog.getByText('删除', { exact: true }).click();
  await expect(page.getByText(`已删除「${editedName}」`).first()).toBeVisible();
  await expect(page.getByText(editedName)).toHaveCount(0);
});

test('系统配置能新增、编辑、停用和删除配置项', async ({ page }) => {
  test.setTimeout(90_000);
  await openAsAdmin(page, '/system/settings');
  await page.getByRole('tab', { name: '系统配置' }).click();

  const suffix = Date.now().toString().slice(-6);
  const key = `task.e2e_option_${suffix}`;
  const label = `真点配置${suffix}`;

  await page.getByRole('button', { name: '新增配置' }).click();
  let dialog = page.getByRole('dialog').last();
  await dialog.getByPlaceholder('例如 file.upload_max_mb').fill(key);
  await dialog.getByPlaceholder('请输入配置名称').fill(label);
  await dialog.getByPlaceholder('请输入当前值').fill('第一版');
  await dialog.getByRole('button', { name: '保存配置' }).click();
  await expect(page.getByText('配置已保存，马上生效').first()).toBeVisible();
  await expect(page.getByText(label).first()).toBeVisible();

  const row = page.getByRole('row', { name: new RegExp(label) });
  await row.getByRole('button', { name: '编辑' }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByPlaceholder('请输入当前值').fill('第二版');
  await dialog.getByRole('button', { name: '保存配置' }).click();
  await expect(page.getByText('第二版').first()).toBeVisible();

  await row.getByRole('button', { name: '停用' }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('停用', { exact: true }).click();
  await expect(page.getByText('配置已停用，马上生效').first()).toBeVisible();

  await row.getByRole('button', { name: '删除' }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('删除', { exact: true }).click();
  await expect(page.getByText('配置已删除').first()).toBeVisible();
  await expect(page.getByText(label)).toHaveCount(0);
});

test('文件中心能真实选择文件上传并看到完成结果', async ({ page }) => {
  await openAsAdmin(page, '/data/file');
  await expect(page.getByText('文件管理').first()).toBeVisible();

  await page.locator('input[type="file"]').first().setInputFiles({
    name: '真点上传.txt',
    mimeType: 'text/plain',
    buffer: Buffer.from('真实上传内容'),
  });

  await expect(page.getByText('已上传 1 个文件').first()).toBeVisible();
  await expect(page.getByText('真点上传.txt').first()).toBeVisible();
});


test('部门管理能真实新增、编辑、停用和删除部门', async ({ page }) => {
  test.setTimeout(90_000);
  await openAsAdmin(page, '/system/dept');

  const suffix = Date.now().toString().slice(-6);
  const name = `真点部门${suffix}`;
  const edited = `${name}改`;

  await page.getByRole('button', { name: '添加部门' }).click();
  let sheet = page.locator('.semi-sidesheet').last();
  await expect(sheet.getByText('上级部门')).toBeVisible();
  await sheet.getByRole('textbox', { name: '部门名称' }).fill(name);
  await sheet.getByRole('button', { name: '创建' }).click();
  await expect(page.getByText(`已添加「${name}」`).first()).toBeVisible();

  await page.getByPlaceholder('搜部门名称').fill(name);
  const row = page.getByRole('row', { name: new RegExp(name) });
  await expect(row.first()).toBeVisible();
  await row.getByRole('button', { name: '编辑' }).click();
  sheet = page.locator('.semi-sidesheet').last();
  await sheet.getByRole('textbox', { name: '部门名称' }).fill(edited);
  await sheet.getByRole('button', { name: '保存' }).click();
  await expect(page.getByText(`已保存「${edited}」`).first()).toBeVisible();

  const editedRow = page.getByRole('row', { name: new RegExp(edited) });
  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('停用', { exact: true }).click();
  let dialog = page.getByRole('dialog').last();
  await dialog.getByText('停用', { exact: true }).click();
  await expect(page.getByText(`已停用「${edited}」`).first()).toBeVisible();

  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('删除', { exact: true }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('删除', { exact: true }).click();
  await expect(page.getByText(`已删除「${edited}」`).first()).toBeVisible();
  await expect(page.getByText(edited)).toHaveCount(0);
});

test('岗位管理能真实新增、编辑、停用和删除岗位', async ({ page }) => {
  test.setTimeout(90_000);
  await openAsAdmin(page, '/system/post');

  const suffix = Date.now().toString().slice(-6);
  const name = `真点岗位${suffix}`;
  const edited = `${name}改`;

  await page.getByRole('button', { name: '添加岗位' }).click();
  let dialog = page.getByRole('dialog').last();
  await dialog.getByPlaceholder('岗位名称').fill(name);
  await dialog.getByRole('button', { name: '创建' }).click();
  await expect(page.getByText(`已添加「${name}」`).first()).toBeVisible();

  await page.getByPlaceholder('搜岗位名称').fill(name);
  const row = page.getByRole('row', { name: new RegExp(name) });
  await expect(row.first()).toBeVisible();
  await row.getByRole('button', { name: '编辑' }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByPlaceholder('岗位名称').fill(edited);
  await dialog.getByRole('button', { name: '保存' }).click();
  await expect(page.getByText(`已保存「${edited}」`).first()).toBeVisible();

  const editedRow = page.getByRole('row', { name: new RegExp(edited) });
  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('停用', { exact: true }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('停用', { exact: true }).click();
  await expect(page.getByText(`已停用「${edited}」`).first()).toBeVisible();

  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('删除', { exact: true }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('删除', { exact: true }).click();
  await expect(page.getByText(`已删除「${edited}」`).first()).toBeVisible();
  await expect(page.getByText(edited)).toHaveCount(0);
});

test('角色管理能真实新增、编辑、停用和删除角色', async ({ page }) => {
  test.setTimeout(90_000);
  await openAsAdmin(page, '/system/role');

  const suffix = Date.now().toString().slice(-6);
  const name = `真点角色${suffix}`;
  const edited = `${name}改`;

  await page.getByRole('button', { name: '添加角色' }).click();
  let sheet = page.locator('.semi-sidesheet').last();
  await sheet.getByPlaceholder('例如“财务”“部门主管”').fill(name);
  await sheet.getByRole('button', { name: '先保存，以后再设' }).click();
  await expect(page.getByText(`已添加「${name}」`).first()).toBeVisible();

  await page.getByPlaceholder('搜角色名称').fill(name);
  const row = page.getByRole('row', { name: new RegExp(name) });
  await expect(row.first()).toBeVisible();
  await row.getByRole('button', { name: '编辑' }).click();
  sheet = page.locator('.semi-sidesheet').last();
  await sheet.getByPlaceholder('例如“财务”“部门主管”').fill(edited);
  await sheet.getByRole('button', { name: '先保存，以后再设' }).click();
  await expect(page.getByText(`已保存「${edited}」`).first()).toBeVisible();

  const editedRow = page.getByRole('row', { name: new RegExp(edited) });
  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('停用', { exact: true }).click();
  let dialog = page.getByRole('dialog').last();
  await dialog.getByText('停用', { exact: true }).click();
  await expect(page.getByText(`已停用「${edited}」`).first()).toBeVisible();

  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('删除', { exact: true }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('删除', { exact: true }).click();
  await expect(page.getByText(`已删除「${edited}」`).first()).toBeVisible();
  await expect(page.getByText(edited)).toHaveCount(0);
});

test('数据字典能真实新增选项组并维护选项', async ({ page }) => {
  test.setTimeout(90_000);
  await openAsAdmin(page, '/data/dict');

  const suffix = Date.now().toString().slice(-6);
  const groupName = `真点选项组${suffix}`;
  const itemName = `真点选项${suffix}`;
  const editedItem = `${itemName}改`;

  await page.getByRole('button', { name: '添加选项组' }).click();
  let dialog = page.getByRole('dialog').last();
  await dialog.getByPlaceholder('例如：客户来源').fill(groupName);
  await dialog.getByText('保存', { exact: true }).click();
  await expect(page.getByText(`已添加「${groupName}」`).first()).toBeVisible();
  await expect(page.getByRole('heading', { name: groupName })).toBeVisible();
  await page.getByRole('button', { name: '添加选项', exact: true }).first().click();
  dialog = page.getByRole('dialog', { name: '添加选项' });
  await expect(dialog).toBeVisible();
  await dialog.getByPlaceholder('例如：展会').fill(itemName);
  await dialog.getByText('保存', { exact: true }).click();
  await expect(page.getByText(`已添加「${itemName}」`).first()).toBeVisible();

  const row = page.getByRole('row', { name: new RegExp(itemName) });
  await row.getByRole('button', { name: '编辑' }).click();
  dialog = page.getByRole('dialog', { name: '编辑选项' });
  await expect(dialog).toBeVisible();
  await dialog.getByPlaceholder('例如：展会').fill(editedItem);
  await dialog.getByText('保存', { exact: true }).click();
  await expect(page.getByText(`已保存「${editedItem}」`).first()).toBeVisible();

  const editedRow = page.getByRole('row', { name: new RegExp(editedItem) });
  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('停用', { exact: true }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('停用', { exact: true }).click();
  await expect(page.getByText(`已停用「${editedItem}」`).first()).toBeVisible();

  await editedRow.getByRole('button', { name: '更多' }).click();
  await page.getByText('删除', { exact: true }).click();
  dialog = page.getByRole('dialog').last();
  await dialog.getByText('删除', { exact: true }).click();
  await expect(page.getByText(`已删除「${editedItem}」`).first()).toBeVisible();
  await expect(page.getByText(editedItem)).toHaveCount(0);
});
