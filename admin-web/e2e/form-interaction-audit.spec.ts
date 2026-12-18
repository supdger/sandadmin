import { expect, test } from '@playwright/test';
import type { Locator } from '@playwright/test';

import {
  AUDIT_SIZES,
  BrowserAudit,
  expectNoBrowserProblems,
  loginAsAdmin,
  openAuditPage,
  dismissImportantPopups,
  waitForPageSettled,
} from './audit-helpers';

interface FormScenario {
  name: string;
  path: string;
  open: string;
  title: string;
  submit: string;
  validation: string;
  cancel?: string;
}

const FORM_SCENARIOS: FormScenario[] = [
  {
    name: '用户管理新增抽屉',
    path: '/system/user',
    open: '添加用户',
    title: '添加用户',
    submit: '创建',
    validation: '请填写姓名',
    cancel: '取消',
  },
  {
    name: '角色管理新增抽屉',
    path: '/system/role',
    open: '添加角色',
    title: '添加角色',
    submit: '保存并设置权限',
    validation: '请填写角色名称',
    cancel: '取消',
  },
  {
    name: '部门管理新增抽屉',
    path: '/system/dept',
    open: '添加部门',
    title: '添加部门',
    submit: '创建',
    validation: '请填写部门名称',
    cancel: '取消',
  },
  {
    name: '岗位管理新增弹窗',
    path: '/system/post',
    open: '添加岗位',
    title: '添加岗位',
    submit: '创建',
    validation: '请填写岗位名称',
    cancel: '取消',
  },
  {
    name: '菜单管理新增分组抽屉',
    path: '/system/menu',
    open: '添加分组',
    title: '添加分组',
    submit: '创建',
    validation: '请填写名称',
    cancel: '取消',
  },
  {
    name: '字典管理新增选项组弹窗',
    path: '/data/dict',
    open: '添加选项组',
    title: '添加选项组',
    submit: '保存',
    validation: '请填写组名称',
    cancel: '取消',
  },
  {
    name: '公告管理写公告抽屉',
    path: '/data/notice',
    open: '写公告',
    title: '写公告',
    submit: '存为草稿',
    validation: '请填写标题',
  },
];

async function layerButton(layer: Locator, name: string, exact = true): Promise<Locator> {
  const byRole = layer.getByRole('button', { name, exact }).first();
  if ((await byRole.count()) > 0) {
    return byRole;
  }
  return layer.locator('button').filter({ hasText: name }).first();
}

for (const size of AUDIT_SIZES) {
  test(`核心表单打开、校验提示与关闭 ${size.width}x${size.height}`, async ({ page }) => {
    test.setTimeout(240_000);
    page.setDefaultTimeout(10_000);
    await page.setViewportSize(size);
    const audit = new BrowserAudit(page);
    audit.start();
    try {
      await loginAsAdmin(page);
      const failures: string[] = [];

      for (const scenario of FORM_SCENARIOS) {
        audit.reset();
        const problems: string[] = [];
        try {
          await openAuditPage(page, scenario.path);
          if (!(await waitForPageSettled(page))) {
            problems.push('页面加载未收敛');
          }
          await dismissImportantPopups(page);
          await page.getByRole('button', { name: scenario.open }).first().click();
          const layer = page.locator('.semi-sidesheet:visible, .semi-modal:visible').last();
          await expect(layer).toBeVisible();
          await expect(layer.getByText(scenario.title).first()).toBeVisible();

          await (await layerButton(layer, scenario.submit)).click();
          await expect(layer.getByText(scenario.validation).first()).toBeVisible();

          const cancel = scenario.cancel ? await layerButton(layer, scenario.cancel) : null;
          if (cancel && (await cancel.count()) > 0) {
            await cancel.click();
          } else {
            await layer.locator('.semi-sidesheet-close, .semi-modal-close').first().click();
          }
          await expect(layer).toBeHidden();
          await expectNoBrowserProblems(page, audit);
        } catch (error) {
          problems.push(error instanceof Error ? error.message : String(error));
          problems.push(...audit.drain());
        }
        if (problems.length > 0) {
          failures.push(`${scenario.name}: ${problems.join(' | ')}`);
        } else {
          console.log(`ok ${scenario.name}`);
        }
      }

      expect(failures, `表单巡检失败 ${failures.length}/${FORM_SCENARIOS.length}`).toEqual([]);
    } finally {
      audit.stop();
    }
  });
}
