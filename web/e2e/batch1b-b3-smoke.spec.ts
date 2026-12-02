import { expect, test } from '@playwright/test';

async function enterBackend(page: import('@playwright/test').Page): Promise<void> {
  await page.goto('/login?dev=1');
  await expect(page.getByText('系统工作台')).toBeVisible({ timeout: 15_000 });
}

test('b3 三个直链页面可打开、返回再进并刷新', async ({ page }) => {
  await enterBackend(page);
  const pages = [
    ['/system/login-log', '登录日志'],
    ['/system/online-users', '在线用户'],
    ['/system/audit-log', '操作审计'],
  ] as const;

  for (const [path, title] of pages) {
    await page.goto(path);
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
    await expect(page.getByText('页面不存在')).toHaveCount(0);
    await page.reload();
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
    await page.goBack();
    await page.goto(path);
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
  }
});

test('登录日志详情打码，操作审计抽屉用白话展示', async ({ page }) => {
  await enterBackend(page);

  await page.goto('/system/login-log');
  await page.getByRole('button', { name: /查看详情/ }).first().click();
  await expect(page.getByText('登录详情')).toBeVisible();
  await expect(page.getByText('网络地址')).toBeVisible();
  await expect(page.getByText(/\*\.\*|\.\*\.\*/).first()).toBeVisible();
  await expect(page.getByRole('button', { name: '删除' })).toHaveCount(0);

  await page.goto('/system/audit-log');
  await page.getByRole('button', { name: /查看改动详情/ }).first().click();
  const detailDrawer = page.locator('.semi-sidesheet-inner');
  await expect(detailDrawer.getByText('改动详情', { exact: true })).toBeVisible();
  await expect(detailDrawer.getByText('做了什么', { exact: true })).toBeVisible();
  await expect(detailDrawer.getByText('停用了账号「张三」')).toBeVisible();
  await expect(detailDrawer).toBeFocused();
  await page.keyboard.press('Tab');
  expect(await page.evaluate(() => document.activeElement?.closest('.semi-sidesheet-inner') !== null)).toBe(true);
  await expect(detailDrawer.getByText('修改项名称')).toBeVisible();
  await expect(detailDrawer.getByText('修改前内容')).toBeVisible();
  await expect(detailDrawer.getByText('修改后内容')).toBeVisible();
  await expect(detailDrawer.getByText('查看明文')).toHaveCount(0);
  await page.keyboard.press('Escape');
  await expect(page.getByText('改动详情', { exact: true })).toBeHidden();
  expect(await page.evaluate(() => document.activeElement?.textContent ?? '')).toContain('查看改动详情');

  await page.goto('/system/audit-log?actor=%E7%B3%BB%E7%BB%9F');
  await page.getByRole('button', { name: /查看改动详情/ }).first().click();
  const backupDrawer = page.locator('.semi-sidesheet-inner');
  await expect(backupDrawer.getByText('完成了每晚数据备份')).toBeVisible();
  await expect(backupDrawer.getByText('这条记录没有字段改动')).toBeVisible();
  await expect(backupDrawer.getByText('这里还没有内容')).toHaveCount(0);
});

test('在线用户强制下线先确认，确认后刷新仍保持模拟下线态', async ({ page }) => {
  await enterBackend(page);
  await page.goto('/system/online-users');
  await expect(page.getByText('张三')).toBeVisible();

  await page.getByRole('button', { name: /强制下线/ }).first().click();
  await expect(page.getByText(/强制下线张三？/)).toBeVisible();
  await expect(page.getByText(/不会真的断开对方设备/)).toBeVisible();
  const cancelButton = page.getByRole('button', { name: '再想想' });
  const okButton = page.getByRole('button', { name: '确认强制下线' });
  await expect(cancelButton).toBeVisible();
  await expect(cancelButton).toHaveAttribute('aria-label', '再想想');
  await expect(okButton).toHaveAttribute('aria-label', '确认强制下线');
  await expect(page.getByRole('button', { name: 'close' })).toHaveCount(0);
  await okButton.click();
  await expect(page.getByText('已下线').first()).toBeVisible();

  await page.reload();
  await expect(page.getByText('已下线').first()).toBeVisible();
});

test('b3 三个页面注入故障时都出现统一系统故障弹窗', async ({ page }) => {
  await enterBackend(page);

  for (const path of ['/system/login-log', '/system/online-users', '/system/audit-log']) {
    await page.goto(`${path}?mock_fault=1`);
    const modal = page.locator('.semi-modal').filter({ hasText: '查询编号' });
    await expect(modal.getByText('系统出了点问题，请稍后再试。')).toBeVisible({ timeout: 15_000 });
    await expect(modal.getByText(/^[2-9A-HJ-KM-NP-Z]{6}$/)).toBeVisible();
    await expect(modal.getByRole('button', { name: '复制查询编号' })).toBeVisible();
    const text = (await modal.innerText()).replace(/[2-9A-HJ-KM-NP-Z]{6}/, '');
    expect(text).not.toContain('INTERNAL_ERROR');
    expect(text).not.toContain('/api/');
  }
});

test('b3 页面深色模式可用，1a 部门页抽查仍能打开', async ({ page }) => {
  await page.addInitScript(() => window.localStorage.setItem('sandadmin.theme', 'dark'));
  await enterBackend(page);

  for (const [path, title] of [
    ['/system/login-log', '登录日志'],
    ['/system/online-users', '在线用户'],
    ['/system/audit-log', '操作审计'],
  ] as const) {
    await page.goto(path);
    await expect(page.getByRole('heading', { name: title })).toBeVisible();
    await expect(page.locator('body')).toHaveAttribute('theme-mode', 'dark');
    const background = await page.evaluate(() => getComputedStyle(document.body).backgroundColor);
    expect(background).not.toBe('rgb(255, 255, 255)');
  }

  await page.goto('/system/dept');
  await expect(page.getByRole('heading', { name: '部门管理' })).toBeVisible();
});
