import { execFileSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { join } from 'node:path';

import { expect, test, type Page } from '@playwright/test';

function optionalEnv(name: string): string {
  return process.env[name]?.trim() ?? '';
}

function assertE2eEnv(): void {
  const names = [
    'SAND_E2E_SETUP_TOKEN',
    'SAND_E2E_PACKAGE_SERVER',
    'SAND_E2E_PG_CONTAINER',
    'SAND_E2E_DB_HOST',
    'SAND_E2E_DB_PORT',
    'SAND_E2E_DB_NAME',
    'SAND_E2E_DB_USER',
    'SAND_E2E_DB_PASSWORD',
    'SAND_E2E_ADMIN_USERNAME',
    'SAND_E2E_ADMIN_PASSWORD',
    'SAND_E2E_ADMIN_PHONE',
    'SAND_E2E_ADMIN_NICKNAME',
  ];
  const missing = names.filter((name) => optionalEnv(name) === '');
  if (missing.length > 0) {
    throw new Error(`缺少 ${missing.join(', ')}：请先经 tests/e2e/accept-install-release.mjs 启动成品包验收`);
  }
}

const baseURL = process.env.SAND_E2E_BASE_URL ?? 'http://127.0.0.1:8791';
const setupToken = optionalEnv('SAND_E2E_SETUP_TOKEN');
const packageServerRoot = optionalEnv('SAND_E2E_PACKAGE_SERVER');
const pgContainer = optionalEnv('SAND_E2E_PG_CONTAINER');
const dbHost = optionalEnv('SAND_E2E_DB_HOST');
const dbPort = optionalEnv('SAND_E2E_DB_PORT');
const dbName = optionalEnv('SAND_E2E_DB_NAME');
const dbUser = optionalEnv('SAND_E2E_DB_USER');
const dbPassword = optionalEnv('SAND_E2E_DB_PASSWORD');
const adminUsername = optionalEnv('SAND_E2E_ADMIN_USERNAME');
const adminPassword = optionalEnv('SAND_E2E_ADMIN_PASSWORD');
const adminPhone = optionalEnv('SAND_E2E_ADMIN_PHONE');
const adminNickname = optionalEnv('SAND_E2E_ADMIN_NICKNAME');

interface PageMonitor {
  problems: string[];
}

interface MenuEntry {
  group: string | null;
  title: string;
  path: string;
}

const menuEntries: MenuEntry[] = [
  { group: null, title: '工作台', path: '/' },
  { group: '系统', title: '用户管理', path: '/system/user' },
  { group: '系统', title: '部门管理', path: '/system/dept' },
  { group: '系统', title: '岗位管理', path: '/system/post' },
  { group: '系统', title: '角色管理', path: '/system/role' },
  { group: '系统', title: '选项管理', path: '/data/dict' },
  { group: '系统', title: '公告管理', path: '/data/notice' },
  { group: '系统', title: '菜单管理', path: '/system/menu' },
  { group: '系统', title: '插件管理', path: '/system/plugins' },
  { group: '系统', title: '系统更新', path: '/system/update' },
  { group: 'SandAI', title: 'AI 对话工作台', path: '/ai/workbench' },
  { group: 'SandAI', title: '模型供应商', path: '/system/ai/providers' },
  { group: 'SandAI', title: '知识库管理', path: '/ai/knowledge' },
];

function monitorPage(page: Page): PageMonitor {
  const monitor: PageMonitor = { problems: [] };
  page.on('console', (message) => {
    if (message.type() === 'error') {
      monitor.problems.push(`console error: ${message.text()}`);
    }
  });
  page.on('pageerror', (error) => {
    monitor.problems.push(`未捕获异常: ${error.message}`);
  });
  page.on('response', (response) => {
    const status = response.status();
    if (response.url().includes('/api/') && (status === 404 || status >= 500)) {
      monitor.problems.push(`接口 ${status}: ${response.url()}`);
    }
  });
  return monitor;
}

function assertNoProblems(monitor: PageMonitor, where: string): void {
  expect(monitor.problems, `${where} 出现前端或接口错误`).toEqual([]);
}

function discardReinstallNoise(monitor: PageMonitor): void {
  const expectedNoise = 'console error: Failed to load resource: the server responded with a status of 403 (Forbidden)';
  monitor.problems = monitor.problems.filter((problem) => problem !== expectedNoise);
}

async function waitInstallReady(page: Page): Promise<void> {
  await expect(page.getByText('环境都就绪了，可以继续。')).toBeVisible({ timeout: 15_000 });
}

async function waitProtectedPage(page: Page, path: string): Promise<void> {
  await page.waitForFunction(
    (expected) => window.location.pathname === expected,
    path,
    { timeout: 15_000 },
  );
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await page.waitForFunction(
    () => !document.querySelector('.semi-spin:not(.semi-spin-hidden)'),
    undefined,
    { timeout: 15_000 },
  );
  await page.waitForTimeout(500);

  const state = await page.evaluate(() => {
    const rootText = document.getElementById('root')?.innerText.trim() ?? '';
    const content = document.querySelector('.semi-layout-content');
    const contentText = content?.textContent?.trim() ?? rootText;
    const documentWidth = document.documentElement.clientWidth;
    const scrollWidth = Math.max(document.documentElement.scrollWidth, document.body?.scrollWidth ?? 0);
    return { rootText, contentText, documentWidth, scrollWidth };
  });
  expect(state.contentText.length, `${path} 内容区疑似空白`).toBeGreaterThanOrEqual(5);
  for (const title of ['页面不存在', '没有权限', '出了点问题']) {
    expect(state.rootText, `${path} 不应进入错误态 ${title}`).not.toContain(title);
  }
  expect(
    state.scrollWidth,
    `${path} 横向溢出：scrollWidth=${state.scrollWidth}, clientWidth=${state.documentWidth}`,
  ).toBeLessThanOrEqual(state.documentWidth + 1);
}

async function waitReadyEndpoint(): Promise<void> {
  const deadline = Date.now() + 90_000;
  let last = '尚未请求';
  while (Date.now() < deadline) {
    try {
      const response = await fetch(`${baseURL}/health/ready`, { cache: 'no-store' });
      const body = await response.text();
      last = `HTTP ${response.status} ${body.slice(0, 300)}`;
      if (response.status === 200) {
        const parsed = JSON.parse(body) as { status?: string };
        expect(parsed.status).toBe('ready');
        return;
      }
    } catch (error) {
      last = error instanceof Error ? error.message : String(error);
    }
    await new Promise((resolve) => setTimeout(resolve, 1_000));
  }
  throw new Error(`/health/ready 90 秒内未就绪：${last}`);
}

function readCaptchaCenters(captchaId: string): number[] {
  if (!/^[0-9a-f]{64}$/.test(captchaId)) {
    throw new Error('验证码编号形状非法');
  }
  const sql = `SELECT centers_json::text FROM sand_system_login_captcha WHERE captcha_key = '${captchaId}'`;
  const output = execFileSync(
    'docker',
    [
      'exec',
      '-e',
      `PGPASSWORD=${dbPassword}`,
      pgContainer,
      'psql',
      '-U',
      dbUser,
      '-d',
      dbName,
      '-Atc',
      sql,
    ],
    { encoding: 'utf8' },
  ).trim();
  const parsed: unknown = JSON.parse(output);
  if (!Array.isArray(parsed) || parsed.length !== 6 || parsed.some((value) => !Number.isFinite(value))) {
    throw new Error(`验证码坐标形状非法：${output}`);
  }
  return parsed.map((value) => Number(value));
}

async function solveClickCaptcha(page: Page): Promise<void> {
  const image = page.getByTestId('captcha-image');
  await expect(image).toBeVisible({ timeout: 15_000 });
  const captchaId = await image.getAttribute('data-captcha-id');
  if (!captchaId) {
    throw new Error('验证码图片缺少 data-captcha-id');
  }
  const centers = readCaptchaCenters(captchaId);
  const box = await image.boundingBox();
  if (!box) {
    throw new Error('验证码图片不可点击');
  }
  const natural = await image.evaluate((node) => {
    const element = node as HTMLImageElement;
    return { width: element.naturalWidth || 300, height: element.naturalHeight || 160 };
  });
  for (let index = 0; index < 3; index += 1) {
    const x = centers[index * 2] * (box.width / natural.width);
    const y = centers[index * 2 + 1] * (box.height / natural.height);
    await page.mouse.click(box.x + x, box.y + y);
    await page.waitForTimeout(150);
  }
  await expect(page.getByTestId('captcha-ok')).toBeVisible({ timeout: 10_000 });
}

async function dismissAnnouncements(page: Page): Promise<void> {
  await page.waitForTimeout(800);
  const confirm = page.getByRole('button', { name: '知道了' }).first();
  for (let index = 0; index < 4; index += 1) {
    if (!(await confirm.isVisible().catch(() => false))) {
      return;
    }
    await confirm.click();
    await page.waitForTimeout(300);
  }
}

async function fillInstallInput(page: Page, label: string, value: string): Promise<void> {
  await page.locator('label', { hasText: label }).locator('input').first().fill(value);
}

async function installFromWizard(page: Page): Promise<void> {
  await page.goto('/');
  await page.waitForFunction(
    () => window.location.pathname === '/install',
    undefined,
    { timeout: 15_000 },
  );
  await expect(page.getByText('安装向导').first()).toBeVisible();
  await waitInstallReady(page);
  await page.getByRole('button', { name: '下一步' }).click();

  await fillInstallInput(page, '一次性安装令牌', setupToken);
  await fillInstallInput(page, '数据库主机', dbHost);
  await fillInstallInput(page, '端口', dbPort);
  await fillInstallInput(page, '数据库名', dbName);
  await fillInstallInput(page, '数据库账号', dbUser);
  await fillInstallInput(page, '数据库密码', dbPassword);
  await fillInstallInput(page, '管理员账号', adminUsername);
  await fillInstallInput(page, '手机号', adminPhone);
  await fillInstallInput(page, '姓名', adminNickname);
  await fillInstallInput(page, '登录密码', adminPassword);
  await fillInstallInput(page, '确认密码', adminPassword);

  await page.getByRole('button', { name: '测试连接' }).click();
  await expect(page.getByText(/连接成功：/)).toBeVisible({ timeout: 20_000 });
  await page.getByRole('button', { name: '下一步' }).click();
  await expect(page.getByText('请确认信息，点击开始安装后请不要关闭页面。')).toBeVisible();

  await Promise.all([
    page.waitForResponse(
      (response) =>
        response.url().includes('/api/setup/install') &&
        response.request().method() === 'POST' &&
        response.status() === 200,
      { timeout: 120_000 },
    ),
    page.getByRole('button', { name: '开始安装' }).click(),
  ]);
  await expect(page.getByText('管理员账号已经建好，正在带您去登录页。')).toBeVisible({ timeout: 20_000 });
}

async function assertInstallLocked(page: Page): Promise<void> {
  expect(existsSync(join(packageServerRoot, 'runtime', 'install.lock'))).toBe(true);
  expect(existsSync(join(packageServerRoot, 'runtime', 'setup.token'))).toBe(false);
  await waitReadyEndpoint();

  const reinstall = await page.evaluate(async (token) => {
    const response = await fetch('/api/setup/install', {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        'X-Setup-Token': token,
      },
      credentials: 'include',
      body: JSON.stringify({}),
    });
    return { status: response.status, body: await response.text() };
  }, setupToken);
  expect([403, 409], `/api/setup/install 必须拒绝重装：${reinstall.status} ${reinstall.body}`).toContain(
    reinstall.status,
  );

  await page.goto('/install');
  await page.waitForFunction(
    () => window.location.pathname === '/login',
    undefined,
    { timeout: 15_000 },
  );
}

async function login(page: Page): Promise<void> {
  await expect(page.getByPlaceholder('请输入用户名')).toBeVisible({ timeout: 15_000 });
  await page.getByPlaceholder('请输入用户名').fill(adminUsername);
  await page.getByPlaceholder('请输入密码').fill(adminPassword);
  await solveClickCaptcha(page);
  await page.getByRole('button', { name: '登录' }).click();
  await page.waitForFunction(
    () => window.location.pathname === '/',
    undefined,
    { timeout: 20_000 },
  );
  await waitProtectedPage(page, '/');
  await dismissAnnouncements(page);
}

async function openMenuEntry(page: Page, entry: MenuEntry): Promise<void> {
  const sidebar = page.locator('aside').first();
  await expect(sidebar).toBeVisible();
  const item = sidebar.getByText(entry.title, { exact: true }).first();
  if (entry.group !== null && !(await item.isVisible().catch(() => false))) {
    await sidebar.getByText(entry.group, { exact: true }).first().click();
  }
  await expect(item).toBeVisible({ timeout: 5_000 });
  await item.click();
  await waitProtectedPage(page, entry.path);
}

async function clickWholeSite(page: Page, monitor: PageMonitor): Promise<void> {
  for (const entry of menuEntries) {
    await openMenuEntry(page, entry);
    assertNoProblems(monitor, `${entry.title}（${entry.path}）`);
  }
}

test('成品包网页安装、真实登录、核心菜单与 SandAI 全站验收', async ({ page }) => {
  test.setTimeout(420_000);
  assertE2eEnv();
  const monitor = monitorPage(page);

  await page.setViewportSize({ width: 1440, height: 900 });
  await installFromWizard(page);
  assertNoProblems(monitor, '1440px 网页安装向导');
  await assertInstallLocked(page);
  discardReinstallNoise(monitor);
  assertNoProblems(monitor, '安装落锁与就绪探针');
  await login(page);
  assertNoProblems(monitor, '1440px 真实登录');
  await clickWholeSite(page, monitor);

  await page.setViewportSize({ width: 1280, height: 800 });
  await page.goto('/');
  await waitProtectedPage(page, '/');
  await clickWholeSite(page, monitor);
  assertNoProblems(monitor, '1280px 全站巡检');
});
