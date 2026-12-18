import { expect } from '@playwright/test';
import type { ConsoleMessage, Page, Request, Response } from '@playwright/test';

const STATIC_RESOURCE_TYPES = new Set(['document', 'script', 'stylesheet', 'image', 'font', 'media']);
const ERROR_TITLES = ['页面不存在', '没有权限', '出了点问题'];

export interface PageSize {
  width: number;
  height: number;
}

export const AUDIT_SIZES: PageSize[] = [
  { width: 1440, height: 900 },
  { width: 1280, height: 800 },
];

/** 单页浏览器证据：console/pageerror 与静态资源状态。 */
export class BrowserAudit {
  private problems: string[] = [];

  private readonly onConsole = (message: ConsoleMessage): void => {
    if (message.type() === 'error') {
      this.problems.push(`console.error: ${message.text()}`);
    }
  };

  private readonly onPageError = (error: Error): void => {
    this.problems.push(`pageerror: ${error.message}`);
  };

  private readonly onResponse = (response: Response): void => {
    const type = response.request().resourceType();
    if (STATIC_RESOURCE_TYPES.has(type) && response.status() >= 400) {
      this.problems.push(`静态资源 ${response.status()}: ${response.url()}`);
    }
  };

  private readonly onRequestFailed = (request: Request): void => {
    if (STATIC_RESOURCE_TYPES.has(request.resourceType())) {
      this.problems.push(`静态资源加载失败: ${request.url()} ${request.failure()?.errorText ?? ''}`);
    }
  };

  constructor(private readonly page: Page) {}

  start(): void {
    this.page.on('console', this.onConsole);
    this.page.on('pageerror', this.onPageError);
    this.page.on('response', this.onResponse);
    this.page.on('requestfailed', this.onRequestFailed);
  }

  reset(): void {
    this.problems = [];
  }

  drain(): string[] {
    const current = this.problems;
    this.problems = [];
    return current;
  }

  stop(): void {
    this.page.off('console', this.onConsole);
    this.page.off('pageerror', this.onPageError);
    this.page.off('response', this.onResponse);
    this.page.off('requestfailed', this.onRequestFailed);
  }
}

export async function waitForMockSession(page: Page): Promise<void> {
  await page.waitForFunction(async () => {
    try {
      const response = await fetch('/api/admin/v1/me', { cache: 'no-store' });
      return response.status === 200 && (response.headers.get('content-type') ?? '').includes('json');
    } catch {
      return false;
    }
  });
}

export async function dismissImportantPopups(page: Page): Promise<void> {
  const confirm = page.getByRole('button', { name: '知道了' }).first();
  await confirm.waitFor({ state: 'visible', timeout: 5_000 }).catch(() => undefined);
  for (let index = 0; index < 4 && (await confirm.isVisible().catch(() => false)); index += 1) {
    const readResponse = page.waitForResponse(
      (response) => /\/announcements\/[^/]+\/read/.test(response.url()) && response.request().method() === 'POST',
      { timeout: 5_000 },
    );
    await confirm.click();
    expect((await readResponse).status()).toBe(200);
    await page.waitForTimeout(250);
  }
  await expect(page.locator('.semi-modal-wrap')).toHaveCount(0);
}

export async function loginAsAdmin(page: Page): Promise<void> {
  await page.goto('/login', { waitUntil: 'domcontentloaded' });
  const username = page.getByPlaceholder('请输入用户名');
  const password = page.getByPlaceholder('请输入密码');
  const submit = page.getByRole('button', { name: '登录' });
  await expect(username).toBeVisible();
  await expect(password).toBeVisible();
  await expect(submit).toBeEnabled();
  await username.fill('admin');
  await password.fill('Admin@123456');
  await submit.click();
  await page.waitForURL((url) => url.pathname !== '/login', { timeout: 15_000 });
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await waitForMockSession(page);
  await dismissImportantPopups(page);
}

export async function openAuditPage(page: Page, path: string): Promise<void> {
  await page.goto(path, { waitUntil: 'domcontentloaded' });
  await page.waitForSelector('#root > *', { timeout: 15_000 });
}

export async function waitForPageSettled(page: Page): Promise<boolean> {
  return page
    .waitForFunction(
      () => !document.querySelector('.semi-spin:not(.semi-spin-hidden)'),
      undefined,
      { timeout: 10_000 },
    )
    .then(() => true)
    .catch(() => false);
}

export async function visiblePageProblems(page: Page): Promise<string[]> {
  const result = await page.evaluate(() => {
    const rootText = document.getElementById('root')?.innerText.trim() ?? '';
    const doc = document.documentElement;
    return {
      rootText,
      scrollWidth: doc.scrollWidth,
      clientWidth: doc.clientWidth,
    };
  });
  const problems: string[] = [];
  if (result.rootText.length < 20) {
    problems.push(`页面内容过短（${result.rootText.length} 字符），疑似空白页`);
  }
  for (const title of ERROR_TITLES) {
    if (result.rootText.includes(title)) {
      problems.push(`页面呈现错误态「${title}」`);
    }
  }
  if (result.scrollWidth > result.clientWidth + 2) {
    problems.push(`横向溢出 ${result.scrollWidth - result.clientWidth}px`);
  }
  return problems;
}

export async function expectNoBrowserProblems(page: Page, audit: BrowserAudit): Promise<void> {
  const browserProblems = audit.drain();
  expect(browserProblems, '浏览器 console/pageerror/静态资源必须零报错').toEqual([]);
  expect(await visiblePageProblems(page), '页面必须可见且无横向溢出').toEqual([]);
}
