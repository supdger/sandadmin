import { expect, type Page } from '@playwright/test';

import { test } from './sandai-test';

import {
  openProvidersWithMock,
  sandAiProviderWrites,
  sandAiViewports,
} from './sandai-fixture';

async function chooseAnthropic(page: Page): Promise<void> {
  const driverField = page.locator('.semi-form-field').filter({ hasText: '服务类型' }).last();
  await driverField.locator('.semi-select').click();
  await page.locator('.semi-select-option').filter({ hasText: 'Anthropic' }).last().click();
  await expect(driverField.locator('.semi-select-selection-text')).toHaveText('Anthropic');
}

async function fillProviderForm(
  page: Page,
  values: { name: string; endpoint: string; model: string; apiKey?: string; anthropic?: boolean },
): Promise<void> {
  await page.getByPlaceholder('例如：DeepSeek、OpenRouter、Claude').fill(values.name);
  if (values.anthropic) {
    await chooseAnthropic(page);
  }
  await page
    .getByPlaceholder('https://api.deepseek.com 或 https://api.anthropic.com')
    .fill(values.endpoint);
  await page
    .getByPlaceholder('例如：deepseek-chat、gpt-4o-mini、claude-sonnet')
    .fill(values.model);
  if (values.apiKey !== undefined) {
    const createKey = page.getByPlaceholder('只保存在服务器加密存储里');
    const editKey = page.getByPlaceholder('留空就不改原来的 Key');
    if (await createKey.count()) {
      await createKey.fill(values.apiKey);
    } else {
      await editKey.fill(values.apiKey);
    }
  }
}

for (const viewport of sandAiViewports) {
  test(`模型供应商新增编辑、脱敏回显与连通性测试 ${viewport.width}x${viewport.height}`, async ({ page }) => {
    const providerPage = await openProvidersWithMock(page, viewport);
    test.skip(!providerPage.available, '供应商管理页由并行 PR #224 提供；当前基线分支尚未合入该页面');
    const assertNoFatalErrors = providerPage.assertNoFatalErrors;

    await expect(page.getByText('还没有 AI 服务商')).toBeVisible();
    await page.getByRole('button', { name: '添加第一个服务商' }).click();
    await expect(page.getByText('添加 AI 服务商')).toBeVisible();
    await fillProviderForm(page, {
      name: 'OpenRouter 验收',
      endpoint: 'https://openrouter.ai',
      model: 'openai/gpt-4o-mini',
      apiKey: 'sk-openai-9999',
    });
    await page.getByRole('button', { name: '添加', exact: true }).click();
    await expect(page.getByText('已添加「OpenRouter 验收」')).toBeVisible();
    const openAiRow = page.locator('tr', { hasText: 'OpenRouter 验收' });
    await expect(openAiRow).toContainText('OpenAI 兼容');
    await expect(openAiRow).toContainText('•••• 9999');
    expect(await page.locator('#root').innerText()).not.toContain('sk-openai-9999');

    await page.getByRole('button', { name: '添加服务商' }).click();
    await fillProviderForm(page, {
      name: 'Claude 验收',
      endpoint: 'https://api.anthropic.com',
      model: 'claude-sonnet-4-5',
      apiKey: 'sk-claude-abcd',
      anthropic: true,
    });
    await page.getByRole('button', { name: '添加', exact: true }).click();
    await expect(page.getByText('已添加「Claude 验收」')).toBeVisible();
    const anthropicRow = page.locator('tr', { hasText: 'Claude 验收' });
    await expect(anthropicRow).toContainText('Anthropic');
    await expect(anthropicRow).toContainText('•••• abcd');
    expect(await page.locator('#root').innerText()).not.toContain('sk-claude-abcd');

    await openAiRow.getByRole('button', { name: '编辑' }).click();
    await expect(page.getByText('编辑 AI 服务商')).toBeVisible();
    const openAiKeyInput = page.getByPlaceholder('留空就不改原来的 Key');
    await expect(openAiKeyInput).toHaveValue('');
    await expect(page.getByText('已保存，末四位 9999；留空表示不修改')).toBeVisible();
    await page
      .getByPlaceholder('https://api.deepseek.com 或 https://api.anthropic.com')
      .fill('https://bad.example.com');
    await page.getByRole('button', { name: '保存', exact: true }).click();
    await expect(page.getByText('已保存「OpenRouter 验收」')).toBeVisible();
    await expect(openAiRow).toContainText('•••• 9999');

    await anthropicRow.getByRole('button', { name: '编辑' }).click();
    const anthropicKeyInput = page.getByPlaceholder('留空就不改原来的 Key');
    await expect(anthropicKeyInput).toHaveValue('');
    await anthropicKeyInput.fill('sk-claude-5678');
    await page.getByRole('button', { name: '保存', exact: true }).click();
    await expect(page.getByText('已保存「Claude 验收」')).toBeVisible();
    await expect(anthropicRow).toContainText('•••• 5678');
    const rootAfterEdit = await page.locator('#root').innerText();
    expect(rootAfterEdit).not.toContain('sk-claude-5678');
    expect(rootAfterEdit).not.toContain('sk-claude-abcd');

    await openAiRow.getByRole('button', { name: '测试连接' }).click();
    await expect(page.getByText('连接失败：对方服务拒绝连接，请检查地址和 Key（801 毫秒）')).toBeVisible();
    await expect(openAiRow).toContainText('对方服务拒绝连接，请检查地址和 Key');
    await expect(openAiRow).toContainText('801 毫秒');

    await anthropicRow.getByRole('button', { name: '测试连接' }).click();
    await expect(page.getByText('连接成功，延迟 128 毫秒')).toBeVisible();
    await expect(anthropicRow).toContainText('连接成功');
    await expect(anthropicRow).toContainText('128 毫秒');

    const writes = await sandAiProviderWrites(page);
    expect(writes.filter((write) => write.method === 'POST')).toHaveLength(2);
    expect(writes.filter((write) => write.method === 'PUT')).toHaveLength(2);
    const openAiEdit = writes.find(
      (write) => write.method === 'PUT' && (write.body as Record<string, unknown>).name === 'OpenRouter 验收',
    );
    expect(openAiEdit?.body).not.toHaveProperty('api_key');
    expect((openAiEdit?.body as Record<string, unknown>).endpoint).toBe('https://bad.example.com');
    assertNoFatalErrors();
  });
}
