import { aiAcceptanceState, installAiStreamMock } from '../support/ai-stream-mock';
import { apiFetch, dismissPopups, loginAsAdmin, openClientRoute, watchPageProblems } from '../support/browser';
import { expectOkEnvelope } from '../support/contracts';
import { aiPluginCode, isRealAcceptance } from '../support/env';
import { installN00RuntimeMock } from '../support/n00-runtime-mock';
import { expect, test } from '../support/test';

test.describe('@ai-optional 独立 AI 插件流式交互', () => {
  test('检测到已启用 sand-ai 时验证流式对话与确认卡，未启用则明确跳过', async ({ page }) => {
    const assertNoProblems = watchPageProblems(page);
    await loginAsAdmin(page);
    if (!isRealAcceptance) {
      await installN00RuntimeMock(page, {
        plugins: [{ app: aiPluginCode, name: 'AI 助手', state: 'enabled' }],
      });
    }

    const runtime = await apiFetch(page, '/api/admin/v1/plugins/runtime');
    const runtimePayload = runtime.status === 200 ? expectOkEnvelope(runtime.body) : { plugins: [] };
    const aiEnabled = ((runtimePayload.plugins ?? []) as Array<{ app?: string; state?: string }>).some(
      (plugin) => plugin.app === aiPluginCode && plugin.state === 'enabled',
    );
    test.skip(!aiEnabled, `未检测到已启用的 ${aiPluginCode} 插件，这是条件跳过，不是失败`);

    if (!isRealAcceptance) {
      await installAiStreamMock(page);
    }
    await openClientRoute(page, '/ai/workbench');
    await dismissPopups(page);
    await expect(page.getByText('SandAI 对话工作台').last()).toBeVisible();

    await page.getByRole('button', { name: /新会话/ }).click();
    const input = page.getByPlaceholder('输入消息，Enter 发送，Shift+Enter 换行');
    await input.fill('请查询验收法规');
    await page.getByRole('button', { name: '发送' }).click();

    await expect(page.getByText('根据验收资料')).toBeVisible();
    await expect(page.getByText('根据验收资料给出回答[1]。').first()).toBeVisible();
    await expect(page.getByText('验收卡片已生成')).toBeVisible();
    await expect(page.getByText('行布局已渲染')).toBeVisible();
    await page.getByRole('button', { name: '刷新验收数据' }).click();
    await expect(page.getByText(/输入\s*8\s*\/\s*输出\s*13\s*tokens/).first()).toBeVisible();

    if (!isRealAcceptance) {
      await expect.poll(async () => (await aiAcceptanceState(page)).streamRequests.length).toBe(2);
      const state = await aiAcceptanceState(page);
      expect(state.streamRequests[1].body).toMatchObject({
        message: '请刷新验收数据',
        action_context: expect.objectContaining({ name: 'refresh' }),
      });
    }
    assertNoProblems();
  });
});
