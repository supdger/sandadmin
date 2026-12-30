import { expect, type Page } from '@playwright/test';

import { adminAccount, isRealAcceptance, type AcceptanceAccount } from './env';

export interface ApiFetchResult {
  status: number;
  body: unknown;
  headers: Record<string, string>;
  text: string;
}

export interface ApiFetchOptions {
  method?: 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
  body?: unknown;
  headers?: Record<string, string>;
  rawBody?: string;
}

export async function apiFetch(page: Page, path: string, options: ApiFetchOptions = {}): Promise<ApiFetchResult> {
  return page.evaluate(
    async ({ targetPath, requestOptions }) => {
      const headers: Record<string, string> = {
        'x-requested-with': 'XMLHttpRequest',
        ...(requestOptions.headers ?? {}),
      };
      let body: string | undefined = requestOptions.rawBody;
      if (body === undefined && requestOptions.body !== undefined) {
        headers['content-type'] = headers['content-type'] ?? 'application/json';
        body = JSON.stringify(requestOptions.body);
      }
      const response = await fetch(targetPath, {
        method: requestOptions.method ?? 'GET',
        headers,
        body,
        credentials: 'include',
        cache: 'no-store',
      });
      const text = await response.text();
      let parsed: unknown = null;
      try {
        parsed = text ? JSON.parse(text) : null;
      } catch {
        parsed = null;
      }
      return {
        status: response.status,
        body: parsed,
        headers: Object.fromEntries(response.headers.entries()),
        text,
      };
    },
    { targetPath: path, requestOptions: options },
  );
}

export async function waitForMockApi(page: Page): Promise<void> {
  if (isRealAcceptance) {
    return;
  }
  await page.waitForFunction(async () => {
    try {
      const response = await fetch('/api/admin/v1/auth/captcha', { cache: 'no-store' });
      return response.status === 200 && (response.headers.get('content-type') ?? '').includes('json');
    } catch {
      return false;
    }
  });
}

export async function dismissPopups(page: Page): Promise<void> {
  const confirm = page.getByRole('button', { name: '知道了' });
  await confirm.waitFor({ state: 'visible', timeout: 1_500 }).catch(() => undefined);
  for (let index = 0; index < 4 && (await confirm.isVisible().catch(() => false)); index += 1) {
    await confirm.click();
    await page.waitForTimeout(200);
  }
  await expect(page.locator('.semi-modal-wrap')).toHaveCount(0);
}

export async function loginAsAdmin(page: Page, account: AcceptanceAccount = adminAccount): Promise<void> {
  await page.goto('/login');
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await waitForMockApi(page);
  await page.getByPlaceholder('请输入用户名').fill(account.username);
  await page.getByPlaceholder('请输入密码').fill(account.password);
  await page.getByRole('button', { name: '登录' }).click();
  await page.waitForURL((url) => url.pathname !== '/login', { timeout: 15_000 });
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await dismissPopups(page);
}

/** 以无权限/少权限账号进入后台。mock 模式用演示会话种子；真实模式必须给验收账号口令。 */
export async function enterAsLimitedUser(page: Page, account: AcceptanceAccount): Promise<void> {
  if (isRealAcceptance) {
    await loginAsAdmin(page, account);
    return;
  }
  await page.addInitScript((username) => {
    window.localStorage.setItem('sandadmin.mockSessionUser', username);
  }, account.username);
  await page.goto('/');
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await waitForMockApi(page);
  await dismissPopups(page);
}

export async function logout(page: Page, nickname = '管理员'): Promise<void> {
  await page.locator('div[role="button"]').filter({ hasText: nickname }).first().click();
  await page.getByText('退出登录', { exact: true }).click();
  await page.waitForURL('**/login**', { timeout: 10_000 });
}

export function watchPageProblems(page: Page): () => void {
  const problems: string[] = [];
  const onConsole = (message: { type: () => string; text: () => string }): void => {
    if (message.type() === 'error' && !message.text().startsWith('Failed to load resource:')) {
      problems.push(`console: ${message.text()}`);
    }
  };
  const onPageError = (error: Error): void => {
    problems.push(`pageerror: ${error.message}`);
  };
  page.on('console', onConsole);
  page.on('pageerror', onPageError);
  return () => {
    page.off('console', onConsole);
    page.off('pageerror', onPageError);
    expect(problems, '页面不能出现浏览器报错').toEqual([]);
  };
}

export async function expectHealthyPage(page: Page, minimumTextLength = 20): Promise<void> {
  await expect(page.locator('#root > *').first()).toBeVisible();
  await expect
    .poll(async () => (await page.locator('#root').innerText()).trim().length, '页面不能一直停在加载态')
    .toBeGreaterThanOrEqual(minimumTextLength);
  const text = await page.locator('#root').innerText();
  for (const bad of ['页面不存在', '没有权限', '出了点问题']) {
    expect(text, `健康页面不能出现错误态 ${bad}`).not.toContain(bad);
  }
}

export async function openClientRoute(page: Page, path: string): Promise<void> {
  await page.evaluate((targetPath) => {
    window.history.pushState({}, '', targetPath);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }, path);
}

/** 让指定接口在 MSW 内直接网络失败，用来验证断网自愈文案。 */
export async function installNetworkFailureMock(page: Page, method: 'get' | 'post' | 'put' | 'patch' | 'delete', path: string): Promise<void> {
  if (isRealAcceptance) {
    return;
  }
  await page.evaluate(async ({ failureMethod, failurePath }) => {
    // @ts-expect-error Vite 只在浏览器运行时解析这个绝对开发路径
    const browserModule = await import('/src/mocks/browser.ts');
    // @ts-expect-error Vite 只在浏览器运行时解析这个依赖预构建路径
    const msw = await import('/node_modules/.vite/deps/msw.js');
    const http = msw.http as unknown as Record<string, (path: string, resolver: () => unknown) => unknown>;
    const response = msw.HttpResponse as unknown as { error: () => unknown };
    browserModule.worker.use(http[failureMethod](failurePath, () => response.error()));
  }, { failureMethod: method, failurePath: path });
}

export interface StaticMockResponse {
  method: 'get' | 'post' | 'put' | 'patch' | 'delete';
  path: string;
  status?: number;
  body: unknown;
  headers?: Record<string, string>;
}

/** 在 dev+MSW 页面内追加 handler；用于 N00 目标端点或错误场景，不依赖 page.route。 */
export async function installStaticMockResponses(page: Page, mocks: StaticMockResponse[]): Promise<void> {
  if (isRealAcceptance) {
    return;
  }
  await page.evaluate(async (definitions) => {
    // @ts-expect-error Vite 只在浏览器运行时解析这个绝对开发路径
    const browserModule = await import('/src/mocks/browser.ts');
    // @ts-expect-error Vite 只在浏览器运行时解析这个依赖预构建路径
    const msw = await import('/node_modules/.vite/deps/msw.js');
    const http = msw.http as unknown as Record<string, (path: string, resolver: () => unknown) => unknown>;
    const response = msw.HttpResponse as unknown as { json: (body: unknown, init?: unknown) => unknown };
    browserModule.worker.use(
      ...definitions.map((definition) =>
        http[definition.method](definition.path, () =>
          response.json(definition.body, {
            status: definition.status ?? 200,
            headers: definition.headers ?? {},
          }),
        ),
      ),
    );
  }, mocks);
}
