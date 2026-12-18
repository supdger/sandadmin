import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

async function login(page: Page): Promise<void> {
  await page.goto('/login');
  await page.getByPlaceholder('请输入用户名').fill('admin');
  await page.getByPlaceholder('请输入密码').fill('Admin@123456');
  await page.getByRole('button', { name: '登录' }).click();
  await page.waitForURL('**/');
  // msw service worker 接管首个新文档前有启动窗口；先等到 /me 真正被 mock
  // 接住，再做整页跳转，避免首个请求漏到 Vite proxy。
  await page.waitForFunction(async () => {
    try {
      const res = await fetch('/api/admin/v1/me', { cache: 'no-store' });
      return res.status === 200 && (res.headers.get('content-type') ?? '').includes('json');
    } catch {
      return false;
    }
  });
}

async function dismissPopups(page: Page): Promise<void> {
  const dialogConfirm = page.getByRole('button', { name: '知道了' });
  await dialogConfirm.waitFor({ state: 'visible', timeout: 5_000 }).catch(() => undefined);
  for (let i = 0; i < 4 && await dialogConfirm.isVisible().catch(() => false); i += 1) {
    const readResponse = page.waitForResponse((response) =>
      /\/announcements\/[^/]+\/read/.test(response.url()) && response.request().method() === 'POST',
    );
    await dialogConfirm.click();
    expect((await readResponse).status()).toBe(200);
    await page.waitForTimeout(300);
  }
  await expect(page.locator('.semi-modal-wrap')).toHaveCount(0);
}

async function openNotifications(page: Page): Promise<void> {
  await page.goto('/notifications');
  await dismissPopups(page);
  await expect(page.getByRole('button', { name: '首页' })).toBeVisible();
}

async function setControl(page: Page, key: 'forceEmpty' | 'rejectCursor', value: boolean): Promise<void> {
  await page.evaluate(
    ([controlKey, controlValue]) => {
      const control = (window as unknown as { __notificationControl?: Record<string, boolean> }).__notificationControl;
      if (!control) throw new Error('mock 场景开关未暴露');
      control[controlKey as string] = controlValue as boolean;
    },
    [key, value],
  );
}

async function expectNoHorizontalOverflow(page: Page, width: number): Promise<void> {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow, `${width}px 不应出现横向溢出`).toBeLessThanOrEqual(1);
}

for (const width of [390, 768]) {
  test(`消息游标分页真实界面 ${width}px`, async ({ page }) => {
    await page.setViewportSize({ width, height: 844 });
    await login(page);
    await openNotifications(page);
    await expect(page.getByRole('button', { name: '上一页' })).toBeVisible();
    await expect(page.getByRole('button', { name: '下一页' })).toBeVisible();
    await expectNoHorizontalOverflow(page, width);
    const before = await page.locator('#root').innerText();
    const nextResponse = page.waitForResponse((response) =>
      response.url().includes('/notifications?') && response.url().includes('cursor=mock-cursor-2'),
    );
    await page.getByRole('button', { name: '下一页' }).click();
    expect((await nextResponse).status()).toBe(200);
    await expect(page.getByRole('button', { name: '上一页' })).toBeEnabled();
    const after = await page.locator('#root').innerText();
    expect(after).not.toBe(before);
  });
}

const desktopSizes = [
  { width: 1280, height: 800 },
  { width: 1366, height: 768 },
  { width: 1440, height: 900 },
];

for (const size of desktopSizes) {
  test(`消息中心空页/错误/翻页真实界面 ${size.width}x${size.height}`, async ({ page }) => {
    await page.setViewportSize(size);
    await login(page);
    await openNotifications(page);
    await expectNoHorizontalOverflow(page, size.width);

    // 空页：强制空数据后切换筛选触发重新拉取，断言空态再恢复。
    await setControl(page, 'forceEmpty', true);
    await page.getByRole('tab', { name: '未读' }).click();
    await expect(page.getByText('消息都看过了')).toBeVisible();
    await setControl(page, 'forceEmpty', false);
    await page.getByRole('tab', { name: '全部' }).click();
    await expect(page.getByRole('button', { name: '下一页' })).toBeVisible();

    // 错误：游标被拒（过期/篡改）必须是真实 422 且字段落在 cursor；
    // 重试后的请求不得再携带旧游标，内容须回到第一页。
    const firstPageText = await page.locator('#root').innerText();
    await setControl(page, 'rejectCursor', true);
    const errorWait = page.waitForResponse((response) =>
      response.url().includes('/notifications?') && response.url().includes('cursor='),
    );
    await page.getByRole('button', { name: '下一页' }).click();
    const errorResponse = await errorWait;
    expect(errorResponse.status(), '游标被拒必须返回 422').toBe(422);
    const errorBody = await errorResponse.json() as { code?: string; fields?: Record<string, unknown> };
    expect(errorBody.code).toBe('VALIDATION_FAILED');
    expect(errorBody.fields, '422 字段错误必须落在 cursor').toHaveProperty('cursor');
    await expect(page.getByText('这一页打不开了')).toBeVisible();
    await expect(page.getByText('分页位置已过期或不正确，请回到第一页重新查看')).toBeVisible();
    await setControl(page, 'rejectCursor', false);
    const retryWait = page.waitForRequest((request) =>
      request.url().includes('/notifications?') && request.url().includes('pagination=cursor'),
    );
    await page.getByRole('button', { name: '重试' }).click();
    const retryRequest = await retryWait;
    expect(
      new URL(retryRequest.url()).searchParams.has('cursor'),
      '重试必须回到第一页，不得携带旧游标',
    ).toBe(false);
    await expect(page.getByRole('button', { name: '下一页' })).toBeVisible();
    await expect(page.getByRole('button', { name: '上一页' })).toBeDisabled();
    expect(await page.locator('#root').innerText(), '重试后内容必须回到第一页').toBe(firstPageText);

    // 翻页：桌面宽度下无横向溢出，下一页内容变化且上一页可用。
    const before = await page.locator('#root').innerText();
    await page.getByRole('button', { name: '下一页' }).click();
    await expect(page.getByRole('button', { name: '上一页' })).toBeEnabled();
    const after = await page.locator('#root').innerText();
    expect(after).not.toBe(before);
    await expectNoHorizontalOverflow(page, size.width);
  });

  test(`部门编辑冲突真实界面 ${size.width}x${size.height}`, async ({ page }) => {
    await page.setViewportSize(size);
    await login(page);
    await page.goto('/system/dept');
    await dismissPopups(page);
    const cell = page.getByText('技术部', { exact: true }).first();
    await cell.waitFor({ state: 'visible', timeout: 15_000 });
    const row = page.locator('tr', { has: cell });
    await row.getByRole('button', { name: '编辑' }).click();
    await expect(page.getByText('上级部门')).toBeVisible();
    const nameInput = page.getByLabel('部门名称');
    await nameInput.fill('技术部草稿');

    // 模拟另一写入者：同一浏览器 mock 内用当前版本成功改一次，部门版本随之推进。
    const outcome = await page.evaluate(async () => {
      const treeResponse = await fetch('/api/admin/v1/depts/tree');
      const treeBody = await treeResponse.json() as { data?: { items?: unknown[] } };
      const flatten = (nodes: Array<{ id: string; name: string; children?: unknown[] }>): Array<{ id: string; name: string }> =>
        nodes.flatMap((node) => [
          { id: node.id, name: node.name },
          ...flatten((node.children ?? []) as Array<{ id: string; name: string; children?: unknown[] }>),
        ]);
      const target = flatten((treeBody.data?.items ?? []) as Array<{ id: string; name: string; children?: unknown[] }>)
        .find((dept) => dept.name === '技术部');
      if (!target) return { status: 0, reason: 'dept-missing' };
      const writeResponse = await fetch(`/api/admin/v1/depts/${target.id}`, {
        method: 'PUT',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ name: '技术部', version: '1' }),
      });
      return { status: writeResponse.status, reason: '' };
    });
    expect(outcome, '另一写入者应成功推进版本').toMatchObject({ status: 200 });

    await page.getByRole('button', { name: '保存' }).click();
    await expect(page.getByText('刚被别人改过。你的修改还保留着，请刷新最新内容后再决定怎么改').first()).toBeVisible();
    await expect(page.getByText('上级部门')).toBeVisible();
    await expect(nameInput).toHaveValue('技术部草稿');
    await expectNoHorizontalOverflow(page, size.width);
  });
}
