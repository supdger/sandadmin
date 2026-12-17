import { expect, request as playwrightRequest, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const BACKEND_URL = process.env.FULLSTACK_BACKEND_URL ?? 'http://localhost:8787';
const FRONTEND_URL = process.env.FULLSTACK_BASE_URL ?? 'http://localhost:5173';
const TOKEN_KEY = 'sandadmin.token';

let loginRouteStatus = 0;
let logoutRouteStatus = 0;

async function probeAuthRoutes(): Promise<void> {
  const api = await playwrightRequest.newContext({ baseURL: FRONTEND_URL });
  const login = await api.post('/api/auth/login', {
    data: { username: 'admin', password: 'SandDemo#2026' },
    failOnStatusCode: false,
  });
  const logout = await api.post('/api/auth/logout', { failOnStatusCode: false });
  loginRouteStatus = login.status();
  logoutRouteStatus = logout.status();
  await api.dispose();
}

test.beforeAll(async () => {
  await probeAuthRoutes();
});

async function fillLogin(page: Page, username: string, password: string): Promise<void> {
  await page.goto('/login');
  const otherAccount = page.getByRole('button', { name: '用其他账号登录' });
  const submit = page.getByRole('button', { name: '登录' });
  await expect(otherAccount.or(submit)).toBeVisible({ timeout: 20_000 });
  if (await otherAccount.isVisible().catch(() => false)) {
    await otherAccount.click();
  }
  await page.getByPlaceholder('请输入用户名').fill(username);
  await page.getByPlaceholder('请输入密码').fill(password);
  await page.getByRole('button', { name: '登录' }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });
}

async function logoutFromUi(page: Page): Promise<void> {
  await page.getByRole('button', { name: /系统管理员|运维值班员|审计观察员/ }).click();
  await page.getByText('退出登录').click();
  await page.waitForURL(/\/login/, { timeout: 20_000 });
}

test('真实服务健康且前端没有 MSW 接管', async ({ page, request }) => {
  const ready = await request.get(`${BACKEND_URL}/health/ready`);
  expect(ready.status()).toBe(200);
  const body = await ready.json() as {
    status?: string;
    checks?: Record<string, { status?: string; pending?: number }>;
  };
  expect(body.status).toBe('ready');
  expect(body.checks?.database?.status).toBe('ok');
  expect(body.checks?.redis?.status).toBe('ok');
  expect(body.checks?.migration?.pending).toBe(0);

  await page.goto('/login');
  await expect(page.getByText('开发模式：仅本机可用，正式环境会自动关闭')).toBeVisible({ timeout: 20_000 });
  const workers = await page.evaluate(async () => {
    if (!('serviceWorker' in navigator)) {
      return [];
    }
    const registrations = await navigator.serviceWorker.getRegistrations();
    return registrations.map((item) => item.active?.scriptURL ?? '');
  });
  expect(workers.join('\n')).not.toContain('mockServiceWorker');
});

test('记录真实登录与退出接口在当前基线的状态', async () => {
  console.log(`真实登录接口 /api/auth/login HTTP ${loginRouteStatus}`);
  console.log(`真实退出接口 /api/auth/logout HTTP ${logoutRouteStatus}`);
  expect(loginRouteStatus).toBeGreaterThan(0);
  expect(logoutRouteStatus).toBeGreaterThan(0);
});

test('开发入口进入后，公告新增、编辑并强制刷新验证真实落库', async ({ page }) => {
  test.setTimeout(180_000);
  const suffix = Date.now().toString().slice(-8);
  const title = `真实验收公告 ${suffix}`;
  const editedTitle = `${title}（已编辑）`;

  await page.goto('/login');
  await expect(page.getByRole('button', { name: '一键进入' })).toBeVisible({ timeout: 20_000 });
  await page.getByRole('button', { name: '一键进入' }).click();
  await page.waitForURL((url) => !url.pathname.startsWith('/login'), { timeout: 20_000 });

  await page.goto('/data/notice');
  await expect(page.getByText('公告管理').first()).toBeVisible({ timeout: 20_000 });
  const popupOk = page.getByRole('button', { name: '知道了' });
  await popupOk.waitFor({ state: 'visible', timeout: 5_000 })
    .then(() => popupOk.click())
    .catch(() => undefined);
  await page.getByRole('button', { name: /写公告/ }).click();
  await page.getByPlaceholder('一句话说清楚要通知大家什么').fill(title);
  await page.locator('[contenteditable="true"]').last().fill('这是真实全栈验收写入的正文。');
  await page.getByRole('button', { name: '发布' }).last().click();
  await expect(page.getByText(`发布「${title}」？`)).toBeVisible({ timeout: 20_000 });
  await page.getByRole('dialog', { name: `发布「${title}」？` }).locator('button:has-text("发布")').click();
  await expect(page.getByText(`已发布「${title}」`)).toBeVisible({ timeout: 20_000 });

  await page.goto('/data/notice');
  await page.getByPlaceholder('搜索公告标题').fill(title);
  await expect(page.getByText(title).first()).toBeVisible({ timeout: 20_000 });

  const row = page.locator('tr', { hasText: title }).first();
  await row.getByRole('button', { name: '编辑' }).click();
  await page.getByPlaceholder('一句话说清楚要通知大家什么').fill(editedTitle);
  await page.getByRole('button', { name: '保存修改' }).click();
  await expect(page.getByText(`已保存「${editedTitle}」`)).toBeVisible({ timeout: 20_000 });

  await page.reload();
  await page.getByPlaceholder('搜索公告标题').fill(editedTitle);
  await expect(page.getByText(editedTitle).first()).toBeVisible({ timeout: 20_000 });
});

test('真实登录、权限拦截、退出后旧会话失效', async ({ page }) => {
  test.skip(
    loginRouteStatus === 404 || logoutRouteStatus === 404,
    'PR #200 基线还没有真实登录/退出接口；本项保留给统一会话底座合入后执行',
  );

  await fillLogin(page, 'admin', 'SandDemo#2026');
  await page.goto('/data/notice');
  await expect(page.getByRole('button', { name: /写公告/ })).toBeVisible();
  await logoutFromUi(page);

  await fillLogin(page, 'auditor', 'AuditDemo#2026');
  await page.goto('/data/notice');
  await expect(page.getByText('公告管理').first()).toBeVisible();
  await expect(page.getByRole('button', { name: /写公告/ })).toHaveCount(0);

  const oldToken = await page.evaluate((key) => window.localStorage.getItem(key), TOKEN_KEY);
  expect(oldToken).toBeTruthy();
  await logoutFromUi(page);
  await page.evaluate(([key, token]) => window.localStorage.setItem(key, token), [TOKEN_KEY, oldToken ?? '']);
  await page.goto('/data/notice');
  await page.waitForURL(/\/login/, { timeout: 20_000 });
});
