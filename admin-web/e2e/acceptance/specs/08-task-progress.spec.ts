import { TasksPage } from '../page-objects/TasksPage';
import { apiFetch, expectHealthyPage, loginAsAdmin, openClientRoute, watchPageProblems } from '../support/browser';
import { expect, test } from '../support/test';

test.describe('@core 任务进度展示', () => {
  test('触发异步任务后能看到进度轮询和完成回执，失败原因可读', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);

    const accepted = await apiFetch(page, '/api/admin/v1/users/export', { method: 'POST', body: {} });
    expect([200, 202]).toContain(accepted.status);
    const acceptedPayload = (accepted.body as { data?: { task_id?: string } }).data;
    expect(typeof acceptedPayload?.task_id).toBe('string');
    const taskId = String(acceptedPayload?.task_id);

    const tasks = new TasksPage(page);
    await tasks.open();
    await expectHealthyPage(page);
    await tasks.expectProgressVisible();
    await expect(page.getByText('排队中').or(page.getByText('执行中')).or(page.getByText('已完成')).first()).toBeVisible();

    await openClientRoute(page, `/system/tasks?type=user.export`);
    await expect(page.getByText('user.export').first()).toBeVisible();
    await page.getByRole('button', { name: '详情' }).first().click();
    await expect(page.getByText('任务详情')).toBeVisible();
    await expect(page.locator('.semi-descriptions-key').filter({ hasText: '进度' })).toBeVisible();

    await expect(page.getByText('已完成').first()).toBeVisible({ timeout: 10_000 });
    await expect(page.getByRole('button', { name: '下载结果' }).first()).toBeVisible();
    const finished = await apiFetch(page, `/api/admin/v1/tasks/${encodeURIComponent(taskId)}`);
    expect((finished.body as { data?: { state?: string } }).data?.state).toBe('succeeded');

    const failed = await apiFetch(page, '/api/admin/v1/tasks/task-002');
    expect(failed.status).toBe(200);
    const failedTask = (failed.body as { data?: { state?: string; error?: { message?: string } } }).data;
    expect(failedTask?.state).toBe('failed');
    expect(failedTask?.error?.message).toBeTruthy();
    assertNoProblems();
  });
});
