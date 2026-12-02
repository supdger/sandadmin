import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

// 菜单页冒烟（S-15）：mock 登录后从 /me/menus 取菜单树，逐个 page 节点
// 打开，断言无 JS 报错、无 console error、非空白页、未落到错误态页。
// 外链（type 'link'）与隐藏节点不跑。

interface MenuNode {
  type: string;
  path: string | null;
  children?: MenuNode[];
}

const TOKEN_KEY = 'sandadmin.token';
// ErrorState 的标题文案：菜单页渲染出这些说明走到了 403/404/500/通用错误态。
const ERROR_TITLES = ['页面不存在', '没有权限', '出了点问题'];

async function loginAsAdmin(page: Page): Promise<void> {
  // 不带 dev 参数停在登录页，避免一键进入的自动跳转打断 evaluate。
  await page.goto('/login');
  // bootstrap 要等 msw worker.start 才 render；见到根节点说明 mock 已接管请求。
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  // 本批写边界不放行日常登录提交，冒烟统一走一键进入的 dev-login。
  const token = await page.evaluate(async () => {
    const res = await fetch('/api/auth/dev-login', {
      method: 'POST',
      headers: { 'content-type': 'application/json' },
    });
    const body = (await res.json()) as { data?: { access_token?: string } };
    return body.data?.access_token ?? null;
  });
  expect(token, 'dev-login 应返回 access_token').toBeTruthy();
  await page.evaluate(
    ([key, value]) => window.localStorage.setItem(key, value),
    [TOKEN_KEY, token as string],
  );
}

async function menuPagePaths(page: Page): Promise<string[]> {
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  const items = await page.evaluate(async () => {
    const token = window.localStorage.getItem('sandadmin.token');
    // msw service worker 在新文档上接管请求有启动窗口，
    // 拿到非 JSON 响应（被 bypass 回 index.html）时重试。
    for (let attempt = 0; attempt < 20; attempt++) {
      const res = await fetch('/api/admin/v1/me/menus', {
        headers: { authorization: `Bearer ${token}` },
      });
      if ((res.headers.get('content-type') ?? '').includes('json')) {
        const body = (await res.json()) as { data?: { items?: MenuNode[] } };
        return body.data?.items ?? [];
      }
      await new Promise((resolve) => setTimeout(resolve, 300));
    }
    return null;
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
  walk(items ?? []);
  return paths;
}


test('dev=1 一键进入后台，不需要填写口令', async ({ page }) => {
  await page.goto('/login?dev=1');
  await expect(page).toHaveURL(/\/$/);
  await expect(page.getByText('系统工作台')).toBeVisible({ timeout: 15_000 });
  await expect(page.getByText('管理本单位账号、插件与系统运行状态')).toBeVisible();
});

test('非生产 mock_fault 能触发系统故障弹窗', async ({ page }) => {
  await page.goto('/login?dev=1&redirect=%2Fsystem%2Fuser%3Fmock_fault%3D1');
  const modal = page.locator('.semi-modal').filter({ hasText: '查询编号' });
  await expect(modal.getByText('系统出了点问题，请稍后再试。')).toBeVisible({ timeout: 15_000 });
  await expect(modal.getByText('查询编号', { exact: true })).toBeVisible();
  await expect(modal.getByText(/^[2-9A-HJ-KM-NP-Z]{6}$/)).toBeVisible();
  await expect(modal.getByText(/查询编号：[2-9A-HJ-KM-NP-Z]{6}。把查询编号告诉客服即可。/)).toBeVisible();
  await expect(modal.getByRole('button', { name: '复制查询编号' })).toBeVisible();
  const text = (await modal.innerText()).replace(/[2-9A-HJ-KM-NP-Z]{6}/, '');
  expect(text).not.toContain('HTTP');
  expect(text).not.toContain('请求编号');
  expect(text).not.toContain('INTERNAL_ERROR');
  expect(text).not.toContain('/api/');
});


test('第一批页标题一行展示，关键截断能看全', async ({ page }) => {
  test.setTimeout(120_000);
  await page.setViewportSize({ width: 1280, height: 900 });
  await loginAsAdmin(page);

  // 壳本身没有页头；这里有页头的第一批页面共用同一个 PageHeader。
  const headerPaths = [
    '/',
    '/system/user',
    '/system/dept',
    '/system/post',
    '/data/dict',
    '/system/params',
    '/system/recycle',
  ];
  for (const path of headerPaths) {
    await page.goto(path);
    await page.waitForSelector('#root > *', { timeout: 10_000 });
    const header = await page.evaluate(() => {
      const heading = [...document.querySelectorAll('h4')].find(
        (item) => !item.className.includes('semi-empty-title'),
      );
      const line = heading?.parentElement;
      if (!line) return null;
      const separator = [...line.children].find((item) => item.textContent === ' — ');
      return {
        text: line.textContent,
        height: line.getBoundingClientRect().height,
        hasSeparator: Boolean(separator),
      };
    });
    expect(header, `${path} 应渲染页头`).not.toBeNull();
    expect(header?.hasSeparator, `${path} 标题和说明之间应有间隔线`).toBe(true);
    expect(header?.height, `${path} 标题和说明应保持一行`).toBeLessThanOrEqual(32);
  }

  await page.goto('/data/dict');
  const dictName = page.locator('button span.truncate', { hasText: '审批状态' }).first();
  await expect(dictName).toBeVisible({ timeout: 10_000 });
  const dictMeasure = await dictName.evaluate((item) => ({
    scrollWidth: item.scrollWidth,
    clientWidth: item.clientWidth,
  }));
  if (dictMeasure.scrollWidth > dictMeasure.clientWidth) {
    await dictName.hover();
    await expect(
      page.locator('.semi-tooltip-wrapper').filter({ hasText: '审批状态' }).first(),
    ).toBeVisible();
  } else {
    expect(dictMeasure.clientWidth).toBeGreaterThanOrEqual(dictMeasure.scrollWidth);
  }

  await page.goto('/system/user?role_id=role-tech-lead&post_id=post-1&dept_id=dept-service');
  const keywordInput = page.getByPlaceholder('搜姓名或登录账号');
  await expect(keywordInput).toBeVisible({ timeout: 10_000 });
  const keywordMeasure = await keywordInput.evaluate((input: HTMLInputElement) => {
    const style = getComputedStyle(input);
    const canvas = document.createElement('canvas').getContext('2d');
    if (!canvas) return null;
    canvas.font = `${style.fontSize} ${style.fontFamily}`;
    return {
      textWidth: canvas.measureText(input.placeholder).width,
      usableWidth: input.clientWidth - parseFloat(style.paddingLeft) - parseFloat(style.paddingRight),
    };
  });
  expect(keywordMeasure, '账号搜索占位宽度应可测量').not.toBeNull();
  expect(keywordMeasure?.textWidth).toBeLessThanOrEqual(keywordMeasure?.usableWidth ?? 0);

  await expect(page.locator('.semi-select').filter({ hasText: '高级后端工程师' })).toBeVisible();
  const selectedValues = await page.evaluate(() =>
    [...document.querySelectorAll('.semi-select,.semi-tree-select')].map((control) => {
      const text = control.querySelector('.semi-select-selection-text,.semi-tree-select-selection-content');
      return {
        label: text?.textContent ?? '',
        scrollWidth: text?.scrollWidth ?? 0,
        clientWidth: text?.clientWidth ?? 0,
      };
    }),
  );
  expect(selectedValues.length).toBeGreaterThanOrEqual(3);
  for (const value of selectedValues) {
    expect(value.clientWidth, `${value.label} 筛选值不应截断`).toBeGreaterThanOrEqual(value.scrollWidth);
  }

  await page.goto('/system/dept');
  const disabledLeader = page.getByText('负责人已停用').first();
  await expect(disabledLeader).toBeVisible({ timeout: 10_000 });
  const leaderMeasure = await disabledLeader.evaluate((item) => ({
    height: item.getBoundingClientRect().height,
    scrollWidth: item.scrollWidth,
    clientWidth: item.clientWidth,
  }));
  expect(leaderMeasure.height, '负责人已停用应保持一行').toBeLessThanOrEqual(24);
  expect(leaderMeasure.clientWidth).toBeGreaterThanOrEqual(leaderMeasure.scrollWidth);
});

test('深色模式下第一批菜单页不回落到刺眼白底', async ({ page }) => {
  test.setTimeout(120_000);
  await page.addInitScript(() => window.localStorage.setItem('sandadmin.theme', 'dark'));
  await loginAsAdmin(page);
  await page.goto('/');
  const paths = await menuPagePaths(page);
  for (const path of paths) {
    await page.goto(path);
    await page.waitForSelector('#root > *', { timeout: 10_000 });
    await expect(page.locator('body')).toHaveAttribute('theme-mode', 'dark');
    const background = await page.evaluate(() => getComputedStyle(document.body).backgroundColor);
    expect(background, `${path} 深色模式 body 背景不应是纯白`).not.toBe('rgb(255, 255, 255)');
  }
});

test('每个菜单页可打开且无报错、无空白', async ({ page }) => {
  test.setTimeout(300_000);
  await loginAsAdmin(page);
  await page.goto('/');
  const paths = await menuPagePaths(page);
  expect(paths.length, '/me/menus 应返回至少一个菜单页').toBeGreaterThan(0);

  const failures: string[] = [];
  for (const path of paths) {
    const errors: string[] = [];
    const onConsole = (msg: { type: () => string; text: () => string }): void => {
      if (msg.type() === 'error') {
        errors.push(`console: ${msg.text()}`);
      }
    };
    const onPageError = (err: Error): void => {
      errors.push(`pageerror: ${err.message}`);
    };
    page.on('console', onConsole);
    page.on('pageerror', onPageError);
    try {
      await page.goto(path);
      await page.waitForSelector('#root > *', { timeout: 10_000 });
      // 页面查询没收敛（Spin 不消失）说明有请求挂住或 mock 缺失，也算失败。
      // Semi 的包裹型 Spin 转完后保留 hidden 占位节点，只把未隐藏的算作未收敛。
      const settled = await page
        .waitForFunction(
          () => !document.querySelector('.semi-spin:not(.semi-spin-hidden)'),
          undefined,
          { timeout: 10_000 },
        )
        .then(() => true)
        .catch(() => false);
      if (!settled) {
        errors.push('加载未收敛：页面 Spin 持续存在');
      }

      const horizontalOverflow = await page.evaluate(
        () => document.documentElement.scrollWidth > window.innerWidth,
      );
      if (horizontalOverflow) {
        errors.push('1280 宽下出现页面级横向滚动');
      }
      const rootText = await page.evaluate(
        () => document.getElementById('root')?.innerText.trim() ?? '',
      );
      if (rootText.length < 20) {
        errors.push(`root 内容过短（${rootText.length} 字符），疑似空白页`);
      }
      for (const title of ERROR_TITLES) {
        if (rootText.includes(title)) {
          errors.push(`页面呈现错误态「${title}」`);
        }
      }
    } catch (err) {
      errors.push(`打开失败: ${err instanceof Error ? err.message : String(err)}`);
    } finally {
      page.off('console', onConsole);
      page.off('pageerror', onPageError);
    }
    if (errors.length > 0) {
      failures.push(`${path}: ${errors.join(' | ')}`);
    } else {
      console.log(`ok ${path}`);
    }
  }

  expect(failures, `菜单页冒烟失败 ${failures.length}/${paths.length}`).toEqual([]);
});
