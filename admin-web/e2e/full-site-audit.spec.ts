import { expect, test } from '@playwright/test';

import {
  AUDIT_SIZES,
  BrowserAudit,
  dismissImportantPopups,
  loginAsAdmin,
  openAuditPage,
  visiblePageProblems,
  waitForPageSettled,
} from './audit-helpers';

interface AuditPage {
  name: string;
  path: string;
  evidence: string;
}

interface MenuNode {
  type: string;
  title?: string;
  path?: string | null;
  url?: string | null;
  visible?: boolean;
  children?: MenuNode[];
}

async function menuAuditPages(page: import('@playwright/test').Page): Promise<AuditPage[]> {
  const items = await page.evaluate(async () => {
    const response = await fetch('/api/admin/v1/me/menus', { cache: 'no-store' });
    const body = (await response.json()) as { data?: { items?: MenuNode[] } };
    return body.data?.items ?? [];
  });
  const pages: AuditPage[] = [];
  const walk = (nodes: MenuNode[]): void => {
    for (const node of nodes) {
      const target = node.path?.startsWith('/') ? node.path : node.url?.startsWith('/') ? node.url : null;
      if (node.type === 'page' && target && node.visible !== false) {
        pages.push({ name: node.title || target, path: target, evidence: '' });
      }
      walk(node.children ?? []);
    }
  };
  walk(items);
  return pages;
}

function mergeAuditPages(core: AuditPage[], menuPages: AuditPage[]): AuditPage[] {
  const merged = new Map<string, AuditPage>();
  for (const page of [...core, ...menuPages]) {
    merged.set(page.path, { ...page, evidence: core.find((item) => item.path === page.path)?.evidence ?? page.evidence });
  }
  return [...merged.values()];
}

const CORE_PAGES: AuditPage[] = [
  { name: '工作台', path: '/', evidence: '这里是每天先看的地方' },
  { name: '用户管理', path: '/system/user', evidence: '管理谁能登录后台' },
  { name: '角色管理', path: '/system/role', evidence: '角色决定一个人能看到哪些页面' },
  { name: '部门管理', path: '/system/dept', evidence: '设置公司的部门结构' },
  { name: '岗位管理', path: '/system/post', evidence: '设置公司里有哪些岗位' },
  { name: '菜单管理', path: '/system/menu', evidence: '调整左侧菜单的名字、顺序和分组' },
  { name: '字典管理', path: '/data/dict', evidence: '管理各个下拉框里能选的内容' },
  { name: '文件管理', path: '/data/file', evidence: '系统里上传过的所有文件和图片' },
  { name: '公告管理', path: '/data/notice', evidence: '发给全员或部分部门的公告' },
  { name: '偏好设置', path: '/preferences', evidence: '只在这台电脑上生效' },
  { name: '插件管理', path: '/system/plugins', evidence: '给后台加功能' },
  { name: '系统更新', path: '/system/update', evidence: '一键升级后台和所有已安装的插件' },
  { name: '任务中心', path: '/system/tasks', evidence: '导出、清理这类后台任务' },
  { name: '插件页面', path: '/plugin/sand-hello', evidence: '这是示例插件 sand-hello 的首页' },
];

for (const size of AUDIT_SIZES) {
  test(`全站核心菜单逐页渲染零报错 ${size.width}x${size.height}`, async ({ page }) => {
    test.setTimeout(240_000);
    await page.setViewportSize(size);
    const audit = new BrowserAudit(page);
    audit.start();
    try {
      await loginAsAdmin(page);
      const menuPages = await menuAuditPages(page);
      const targets = mergeAuditPages(CORE_PAGES, menuPages);
      expect(menuPages.length, '/me/menus 必须返回可巡检页面').toBeGreaterThan(0);
      const failures: string[] = [];

      for (const target of targets) {
        audit.reset();
        const problems: string[] = [];
        try {
          await openAuditPage(page, target.path);
          if (!(await waitForPageSettled(page))) {
            problems.push('加载未收敛：页面 Spin 持续存在');
          }
          await page.waitForTimeout(350);
          if (target.evidence && !(await page.getByText(target.evidence).first().isVisible().catch(() => false))) {
            problems.push(`未看到页面特征文案「${target.evidence}」`);
          }
          problems.push(...await visiblePageProblems(page));
        } catch (error) {
          problems.push(`打开失败: ${error instanceof Error ? error.message : String(error)}`);
        }
        problems.push(...audit.drain());
        await dismissImportantPopups(page).catch(() => undefined);

        if (problems.length > 0) {
          failures.push(`${target.name}(${target.path}): ${problems.join(' | ')}`);
        } else {
          console.log(`ok ${target.name} ${target.path}`);
        }
      }

      expect(failures, `全站巡检失败 ${failures.length}/${targets.length}`).toEqual([]);
    } finally {
      audit.stop();
    }
  });
}

