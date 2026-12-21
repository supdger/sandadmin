import { execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import type { AddressInfo } from 'node:net';
import { fileURLToPath } from 'node:url';

import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

// 生产模式全站冒烟：后端 8791 直接托管 admin-web 构建产物，真实数据库、
// 真实登录、不开 Vite dev server、不开 MSW。验证码坐标只从隔离测试库读取，
// 不绕过登录接口本身。

interface MenuNode {
  type: string;
  path: string | null;
  children?: MenuNode[];
}

interface PageMetrics {
  scrollWidth: number;
  clientWidth: number;
  bodyScrollWidth: number;
  contentTextLength: number;
  contentWidth: number;
  contentLeft: number;
  contentTop: number;
  headerBottom: number;
  siderRight: number | null;
}

const REQUIRED_PATHS = [
  '/',
  '/system/user',
  '/system/dept',
  '/system/post',
  '/system/role',
  '/system/role/1/permission',
  '/system/menu',
  '/data/dict',
  '/data/file',
  '/data/notice',
  '/system/plugins',
  '/system/update',
  '/system/tasks',
  '/system/ai/providers',
  '/ai/workbench',
  '/ai/knowledge',
  '/profile',
  '/notifications',
  '/todos',
  '/preferences',
];

const MOBILE_KEY_PATHS = [
  '/',
  '/system/user',
  '/system/ai/providers',
  '/ai/workbench',
  '/ai/knowledge',
  '/data/notice',
];

const ERROR_TITLES = ['页面不存在', '没有权限', '出了点问题'];

function captchaCenters(captchaId: string): number[] {
  const helper = fileURLToPath(new URL('./read-captcha-centers.php', import.meta.url));
  const output = execFileSync('php', [helper, captchaId], { encoding: 'utf8' });
  const centers = JSON.parse(output) as unknown;
  if (!Array.isArray(centers) || centers.length !== 6 || !centers.every((item) => Number.isInteger(item))) {
    throw new Error('测试库验证码坐标格式不完整');
  }
  return centers as number[];
}

async function loginAsAdmin(page: Page): Promise<void> {
  const username = process.env.PROD_SMOKE_ADMIN_USERNAME ?? 'admin';
  const password = process.env.PROD_SMOKE_ADMIN_PASSWORD ?? process.env.SAND_INSTALL_ADMIN_PASSWORD ?? '';
  expect(password, '必须用 PROD_SMOKE_ADMIN_PASSWORD 或 SAND_INSTALL_ADMIN_PASSWORD 提供隔离测试管理员密码').not.toBe('');

  await page.goto('/login');
  const image = page.getByTestId('captcha-image');
  await expect(image).toBeVisible({ timeout: 15_000 });
  const captchaId = await image.getAttribute('data-captcha-id');
  expect(captchaId, '点选验证码编号缺失').toMatch(/^[0-9a-f]{64}$/);
  const centers = captchaCenters(captchaId ?? '');
  const box = await image.boundingBox();
  expect(box, '点选验证码图片没有布局尺寸').not.toBeNull();
  if (!box) {
    return;
  }
  const naturalWidth = await image.evaluate((node) => (node instanceof HTMLImageElement ? node.naturalWidth : box.width));
  const naturalHeight = await image.evaluate((node) => (node instanceof HTMLImageElement ? node.naturalHeight : box.height));
  for (let index = 0; index < 3; index += 1) {
    await page.mouse.click(
      box.x + (centers[index * 2] / naturalWidth) * box.width,
      box.y + (centers[index * 2 + 1] / naturalHeight) * box.height,
    );
  }
  await expect(page.getByTestId('captcha-ok')).toBeVisible({ timeout: 10_000 });

  await page.locator('input[autocomplete="username"]').fill(username);
  await page.locator('input[autocomplete="current-password"]').fill(password);
  await page.locator('button[type="submit"]').click();
  await expect(page).not.toHaveURL(/\/login/, { timeout: 15_000 });
  await page.waitForSelector('.semi-layout-content', { timeout: 15_000 });
}

interface AdminApiResult {
  status: number;
  body: { code?: string; message?: string; data?: unknown };
}

async function adminRequest(
  page: Page,
  method: 'POST' | 'DELETE',
  path: string,
  body?: Record<string, unknown>,
): Promise<unknown> {
  const result = await page.evaluate(async ({ method: requestMethod, path: requestPath, body: requestBody }) => {
    const headers: Record<string, string> = {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'Idempotency-Key': crypto.randomUUID(),
    };
    if (requestBody !== undefined) {
      headers['Content-Type'] = 'application/json';
    }
    const response = await fetch(`/api/admin/v1${requestPath}`, {
      method: requestMethod,
      credentials: 'include',
      headers,
      body: requestBody === undefined ? undefined : JSON.stringify(requestBody),
    });
    const payload = (await response.json()) as { code?: string; message?: string; data?: unknown };
    return { status: response.status, body: payload };
  }, { method, path, body }) as AdminApiResult;
  expect(result.status, `${method} ${path} 失败：${result.body.message ?? result.body.code ?? '无错误信息'}`).toBeLessThan(400);
  return result.body.data;
}

interface SseProbeResult {
  status: number;
  headers: Record<string, string>;
  text: string;
}

/** 用本机临时 OpenAI 兼容上游跑一次真 SSE；只校验协议头与完整 done 帧。 */
async function verifySseStream(page: Page): Promise<void> {
  const upstream = createServer((request, response) => {
    if (request.method === 'POST' && request.url?.endsWith('/v1/chat/completions')) {
      response.writeHead(200, {
        'content-type': 'text/event-stream; charset=utf-8',
        'cache-control': 'no-cache',
      });
      response.write(`data: ${JSON.stringify({ choices: [{ delta: { content: '冒烟' } }] })}\n\n`);
      response.write(`data: ${JSON.stringify({ choices: [], usage: { prompt_tokens: 3, completion_tokens: 2 } })}\n\n`);
      response.end('data: [DONE]\n\n');
      return;
    }
    response.writeHead(404, { 'content-type': 'application/json' });
    response.end('{}');
  });
  await new Promise<void>((resolve, reject) => {
    upstream.once('error', reject);
    upstream.listen(0, '127.0.0.1', () => resolve());
  });
  const address = upstream.address() as AddressInfo;
  let providerId = '';
  let conversationId = '';
  try {
    const provider = await adminRequest(page, 'POST', '/ai/providers', {
      name: `smoke-${Date.now()}`,
      driver: 'openai',
      endpoint: `http://127.0.0.1:${address.port}`,
      model: 'smoke-model',
      api_key: 'smoke00000000',
    }) as { id?: string };
    providerId = provider.id ?? '';
    expect(providerId, '模型供应商创建后缺少编号').not.toBe('');
    const conversation = await adminRequest(page, 'POST', '/ai/conversations', {
      provider_id: providerId,
      title: '生产冒烟',
    }) as { id?: string };
    conversationId = conversation.id ?? '';
    expect(conversationId, 'SandAI 会话创建后缺少编号').not.toBe('');

    const probe = await page.evaluate(async ({ conversationId: id }) => {
      const response = await fetch('/api/admin/v1/ai/conversations/stream', {
        method: 'POST',
        credentials: 'include',
        headers: {
          Accept: 'text/event-stream',
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
          'Idempotency-Key': crypto.randomUUID(),
        },
        body: JSON.stringify({ conversation_id: id, message: '请只回复“冒烟”两个字' }),
      });
      const headers: Record<string, string> = {};
      response.headers.forEach((value, key) => {
        headers[key] = value;
      });
      return { status: response.status, headers, text: await response.text() };
    }, { conversationId }) as SseProbeResult;

    expect(probe.status, `SSE 流式接口状态异常：${probe.text.slice(0, 300)}`).toBe(200);
    expect(probe.headers['content-type'] ?? '', 'SSE 必须声明 text/event-stream').toContain('text/event-stream');
    expect(probe.headers['cache-control'] ?? '', 'SSE 必须禁止缓存').toContain('no-cache');
    expect(probe.headers['x-accel-buffering'] ?? '', 'SSE 必须关闭代理缓冲').toBe('no');
    expect(probe.text, 'SSE 没有输出正文增量').toContain('event: delta');
    expect(probe.text, 'SSE 没有完整收尾 done 帧').toContain('event: done');
  } finally {
    if (conversationId !== '') {
      await adminRequest(page, 'DELETE', `/ai/conversations/${conversationId}`).catch(() => undefined);
    }
    if (providerId !== '') {
      await adminRequest(page, 'DELETE', `/ai/providers/${providerId}`).catch(() => undefined);
    }
    await new Promise<void>((resolve) => upstream.close(() => resolve()));
  }
}

async function menuPagePaths(page: Page): Promise<string[]> {
  const items = await page.evaluate(async () => {
    const res = await fetch('/api/admin/v1/me/menus', { credentials: 'include' });
    if (!res.ok) {
      return [];
    }
    const body = (await res.json()) as { data?: { items?: MenuNode[] } };
    return body.data?.items ?? [];
  });
  const paths: string[] = [];
  const walk = (nodes: MenuNode[]): void => {
    for (const node of nodes) {
      if (node.type === 'page' && node.path) {
        paths.push(node.path);
      }
      if (node.children) {
        walk(node.children);
      }
    }
  };
  walk(items);
  return paths;
}

async function settlePage(page: Page): Promise<void> {
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await page.waitForSelector('.semi-layout-content', { timeout: 15_000 });
  const settled = await page
    .waitForFunction(
      () => !document.querySelector('.semi-spin:not(.semi-spin-hidden)'),
      undefined,
      { timeout: 15_000 },
    )
    .then(() => true)
    .catch(() => false);
  expect(settled, '页面加载动画未收敛').toBe(true);
}

async function inspectLayout(page: Page, mobile: boolean): Promise<PageMetrics> {
  return page.evaluate(() => {
    const content = document.querySelector('.semi-layout-content');
    const header = document.querySelector('.semi-layout-header');
    const sider = document.querySelector('.semi-layout-sider');
    const contentRect = content?.getBoundingClientRect();
    const headerRect = header?.getBoundingClientRect();
    const siderRect = sider?.getBoundingClientRect();
    return {
      scrollWidth: document.documentElement.scrollWidth,
      clientWidth: document.documentElement.clientWidth,
      bodyScrollWidth: document.body?.scrollWidth ?? 0,
      contentTextLength: content?.textContent?.trim().length ?? 0,
      contentWidth: contentRect?.width ?? 0,
      contentLeft: contentRect?.left ?? 0,
      contentTop: contentRect?.top ?? 0,
      headerBottom: headerRect?.bottom ?? 0,
      siderRight: siderRect && siderRect.width > 0 ? siderRect.right : null,
    };
  }).then((metrics) => {
    expect(metrics.scrollWidth, `页面横向溢出：scrollWidth=${metrics.scrollWidth} clientWidth=${metrics.clientWidth}`).toBeLessThanOrEqual(metrics.clientWidth);
    expect(metrics.bodyScrollWidth, `body 横向溢出：scrollWidth=${metrics.bodyScrollWidth} clientWidth=${metrics.clientWidth}`).toBeLessThanOrEqual(metrics.clientWidth);
    expect(metrics.contentTextLength, '页面正文为空').toBeGreaterThan(5);
    expect(metrics.contentWidth, '正文可见宽度过小，布局疑似被遮挡').toBeGreaterThan(mobile ? 240 : 600);
    expect(metrics.contentTop + 1, '正文被顶栏遮挡').toBeGreaterThanOrEqual(metrics.headerBottom);
    if (!mobile && metrics.siderRight !== null) {
      expect(metrics.contentLeft + 1, '正文被侧边栏遮挡').toBeGreaterThanOrEqual(metrics.siderRight);
    }
    return metrics;
  });
}

async function inspectPage(page: Page, path: string, mobile: boolean): Promise<string[]> {
  const problems: string[] = [];
  try {
    await page.goto(path, { waitUntil: 'domcontentloaded' });
    await settlePage(page);
    await inspectLayout(page, mobile);
    const contentText = await page.locator('.semi-layout-content').first().innerText();
    for (const title of ERROR_TITLES) {
      if (contentText.includes(title)) {
        problems.push(`页面呈现错误态「${title}」`);
      }
    }
  } catch (error) {
    problems.push(error instanceof Error ? error.message : String(error));
  }
  return problems;
}

test('生产构建 8791 单端口托管与全站真实浏览器冒烟', async ({ page, request }) => {
  test.setTimeout(420_000);
  const pageErrors: string[] = [];
  const consoleErrors: string[] = [];
  const serverErrors: string[] = [];
  const forbiddenResponses: string[] = [];
  page.on('pageerror', (error) => pageErrors.push(error.message));
  page.on('console', (message) => {
    if (message.type() === 'error') {
      consoleErrors.push(message.text());
    }
  });
  page.on('response', (response) => {
    const url = response.url();
    if (url.includes('/api/') && response.status() >= 500) {
      serverErrors.push(`${response.status()} ${url}`);
    }
    if (url.includes('/api/') && response.status() === 403) {
      forbiddenResponses.push(url);
    }
  });

  const health = await request.get('/health/live');
  expect(health.status(), '8791 后端健康检查不可达').toBe(200);

  const spa = await request.get('/system/user');
  expect(spa.status(), 'SPA 历史路由直刷不能是 404').toBe(200);
  const html = await spa.text();
  const assetPath = html.match(/(?:src|href)="(\/assets\/[^"]+)"/)?.[1];
  expect(assetPath, '生产 index.html 未引用哈希静态资产').toBeTruthy();
  const asset = await request.get(assetPath ?? '');
  expect(asset.status(), '生产静态资产必须直接可由 8791 托管').toBe(200);

  const install = await request.get('/install', { maxRedirects: 0 });
  expect([200, 301, 302, 307, 308], '/install 不能返回 404').toContain(install.status());
  const captcha = await request.get('/api/admin/v1/auth/captcha');
  expect(captcha.status(), '真实登录验证码接口不可用').toBe(200);

  await loginAsAdmin(page);
  await verifySseStream(page);
  const menuPaths = await menuPagePaths(page);
  const paths = [...new Set([...REQUIRED_PATHS, ...menuPaths])];
  for (const required of [
    '/',
    '/system/user',
    '/system/dept',
    '/system/post',
    '/system/role',
    '/data/dict',
    '/data/notice',
    '/system/ai/providers',
    '/ai/workbench',
    '/ai/knowledge',
  ]) {
    expect(paths, `关键已注册页面缺失：${required}`).toContain(required);
  }

  const failures: string[] = [];
  for (const path of paths) {
    const problems = await inspectPage(page, path, false);
    if (problems.length > 0) {
      failures.push(`${path}: ${problems.join(' | ')}`);
    }
  }

  await page.setViewportSize({ width: 390, height: 844 });
  for (const path of MOBILE_KEY_PATHS) {
    const problems = await inspectPage(page, path, true);
    if (problems.length > 0) {
      failures.push(`mobile ${path}: ${problems.join(' | ')}`);
    }
  }

  expect(serverErrors, '生产冒烟出现 5xx 接口报错').toEqual([]);
  expect(pageErrors, '生产冒烟出现未捕获 pageerror').toEqual([]);
  expect(consoleErrors, `生产冒烟出现 console error；403 响应：${forbiddenResponses.join(' | ') || '无'}`).toEqual([]);
  expect(failures, '生产冒烟页面巡检失败').toEqual([]);
});
