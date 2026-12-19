import { expect } from '@playwright/test';

import { test } from './sandai-test';

import {
  openWorkbenchWithMock,
  sandAiState,
  sandAiViewports,
} from './sandai-fixture';

const inputPlaceholder = '输入消息，Enter 发送，Shift+Enter 换行';

async function createConversationAndSend(page: Parameters<typeof sandAiState>[0], message: string): Promise<void> {
  await page.getByRole('button', { name: /新会话/ }).click();
  const input = page.getByPlaceholder(inputPlaceholder);
  await expect(input).toBeEnabled();
  await input.fill(message);
  await page.getByRole('button', { name: '发送' }).click();
}

for (const viewport of sandAiViewports) {
  test(`SSE 流式对话、工具折叠、卡片动作与知识引用 ${viewport.width}x${viewport.height}`, async ({ page }) => {
    const assertNoErrors = await openWorkbenchWithMock(page, viewport, {
      streamMode: 'success',
      includeCitationFrame: true,
    });

    await createConversationAndSend(page, '请查询验收法规');

    // 第一段 delta 先出现，后续帧继续追加，证明不是一次性整段回填。
    await expect(page.getByText('根据验收资料')).toBeVisible();
    await expect(page.getByText('正在生成…')).toBeVisible();
    await expect(page.getByText('根据验收资料给出回答[1]。').first()).toBeVisible();
    await expect(page.getByText('输入 8 / 输出 13 tokens').first()).toBeVisible();

    await expect(page.getByText('工具调用（1）')).toBeVisible();
    await page.getByText('工具调用（1）').click();
    await expect(page.getByText('law_search')).toBeVisible();
    await expect(page.getByText('成功')).toBeVisible();
    await expect(page.getByText('******')).toBeVisible();
    const rootAfterTool = await page.locator('#root').innerText();
    expect(rootAfterTool).not.toContain('sk-should-never-render');

    await expect(page.getByText('验收卡片已生成')).toBeVisible();
    await expect(page.getByText('行布局已渲染')).toBeVisible();
    await expect(page.getByText('列表第一项')).toBeVisible();
    await expect(page.getByText('列表第二项')).toBeVisible();
    await expect(page.locator('.a2ui-surface .semi-divider').first()).toBeVisible();
    const input = page.getByPlaceholder(inputPlaceholder);
    await input.fill('这条草稿不能因为卡片动作丢失');
    await page.getByRole('button', { name: '刷新验收数据' }).click();
    await expect
      .poll(async () => (await sandAiState(page)).streamRequests.length)
      .toBe(2);
    const state = await sandAiState(page);
    expect(state.createRequests).toHaveLength(1);
    expect(state.createRequests[0]).toMatchObject({ provider_id: '11' });
    expect(state.streamRequests[0].body).toMatchObject({
      conversation_id: expect.any(String),
      message: '请查询验收法规',
    });
    expect(state.streamRequests[1].body).toMatchObject({
      message: '请刷新验收数据',
      action_context: {
        name: 'refresh',
        surface_id: 'surface_e2e',
        context: { tool: 'law_search' },
      },
    });
    await expect(input).toHaveValue('这条草稿不能因为卡片动作丢失');

    await expect(page.getByRole('button', { name: '知识来源（1）' }).first()).toBeVisible();
    await page.getByRole('button', { name: '知识来源（1）' }).first().click();
    await expect(page.getByText('验收法规库')).toBeVisible();
    await expect(page.getByText('第一条来源摘要')).toBeVisible();
    await expect(page.getByText('知识库')).toBeVisible();
    assertNoErrors();
  });

  test(`停止生成与错误重试 ${viewport.width}x${viewport.height}`, async ({ page }) => {
    let assertNoErrors = await openWorkbenchWithMock(page, viewport, { streamMode: 'slow' });
    await createConversationAndSend(page, '生成一段很长的验收回答');
    await expect(page.getByText('这一段已经开始生成')).toBeVisible();
    await page.getByRole('button', { name: '停止生成' }).click();
    await expect(page.getByText('已停止生成')).toBeVisible();
    await expect(page.getByPlaceholder(inputPlaceholder)).toBeEnabled();
    assertNoErrors();

    assertNoErrors = await openWorkbenchWithMock(page, viewport, { streamMode: 'errorThenSuccess' });
    await createConversationAndSend(page, '第一次会失败的验收问题');
    await expect(page.getByText('验收线路中断，请重试')).toBeVisible();
    const retryButton = page.getByRole('button', { name: '重试' });
    await expect(retryButton).toBeVisible();
    await retryButton.click();
    await expect(page.getByText('根据验收资料给出回答[1]。').first()).toBeVisible();
    await expect
      .poll(async () => (await sandAiState(page)).streamRequests.length)
      .toBe(2);
    const state = await sandAiState(page);
    expect(state.streamRequests[0].idempotencyKey).not.toBe('');
    expect(state.streamRequests[1].idempotencyKey).toBe(state.streamRequests[0].idempotencyKey);
    expect(state.streamRequests[1].body).toMatchObject({ message: '第一次会失败的验收问题' });
    assertNoErrors();
  });
}

function cardWithComponents(components: unknown[]): unknown {
  return {
    version: '1.0',
    createSurface: {
      surfaceId: 'surface_e2e',
      catalogId: 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json',
      components,
    },
  };
}

function dangerousProtocolCard(): unknown {
  return cardWithComponents([
    { id: 'root', component: 'Card', child: 'body' },
    { id: 'body', component: 'Column', children: ['title', 'dangerous_button'] },
    { id: 'title', component: 'Text', text: '危险协议卡片' },
    {
      id: 'dangerous_button',
      component: 'Button',
      child: 'dangerous_label',
      action: { event: { name: 'refresh', userMessage: 'javascript:alert(1)' } },
    },
    { id: 'dangerous_label', component: 'Text', text: '危险按钮' },
  ]);
}

function deepNestedCard(): unknown {
  const components: Array<Record<string, unknown>> = [{ id: 'root', component: 'Card', child: 'c1' }];
  for (let index = 1; index <= 9; index += 1) {
    components.push({
      id: `c${index}`,
      component: 'Column',
      children: index === 9 ? ['end'] : [`c${index + 1}`],
    });
  }
  components.push({ id: 'end', component: 'Text', text: '超深内容' });
  return cardWithComponents(components);
}

const unsafeCards = [
  {
    name: '未知组件',
    card: cardWithComponents([
      { id: 'root', component: 'Card', child: 'body' },
      { id: 'body', component: 'Column', children: ['evil'] },
      { id: 'evil', component: 'Script', text: 'alert(1)' },
    ]),
  },
  {
    name: '危险协议',
    card: dangerousProtocolCard(),
  },
  {
    name: '超深嵌套',
    card: deepNestedCard(),
  },
];

for (const viewport of sandAiViewports) {
  for (const unsafeCard of unsafeCards) {
    test(`A2UI 安全拒绝${unsafeCard.name} ${viewport.width}x${viewport.height}`, async ({ page }) => {
      const assertNoErrors = await openWorkbenchWithMock(page, viewport, {
        streamMode: 'success',
        card: unsafeCard.card,
      });
      await createConversationAndSend(page, `发送${unsafeCard.name}卡片`);
      await expect(page.getByText('一张交互卡片没有通过安全检查，已拦截')).toBeVisible();
      await expect(page.getByText('验收卡片已生成')).toHaveCount(0);
      await expect(page.getByText('根据验收资料给出回答[1]。').first()).toBeVisible();
      assertNoErrors();
    });
  }
}
