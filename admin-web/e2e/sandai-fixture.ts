import { expect, type Page } from '@playwright/test';

export const sandAiViewports = [
  { width: 1440, height: 900 },
  { width: 1280, height: 800 },
] as const;

export interface AiMockOptions {
  streamMode?: 'success' | 'errorThenSuccess' | 'slow';
  initialMessages?: unknown[];
  card?: unknown;
  includeCitationFrame?: boolean;
}

export async function loginAsAdmin(page: Page): Promise<void> {
  await page.goto('/login');
  await page.waitForSelector('#root > *', { timeout: 15_000 });
  await page.getByPlaceholder('请输入用户名').fill('admin');
  await page.getByPlaceholder('请输入密码').fill('Admin@123456');
  await page.getByRole('button', { name: '登录' }).click();
  await page.waitForURL('**/');
  await page.waitForSelector('#root > *', { timeout: 15_000 });
}

export async function dismissPopups(page: Page): Promise<void> {
  const dialogConfirm = page.getByRole('button', { name: '知道了' });
  await dialogConfirm.waitFor({ state: 'visible', timeout: 2_000 }).catch(() => undefined);
  for (let index = 0; index < 4 && (await dialogConfirm.isVisible().catch(() => false)); index += 1) {
    await dialogConfirm.click();
    await page.waitForTimeout(200);
  }
  await expect(page.locator('.semi-modal-wrap')).toHaveCount(0);
}

export async function openClientRoute(page: Page, path: string): Promise<void> {
  await page.evaluate((targetPath) => {
    window.history.pushState({}, '', targetPath);
    window.dispatchEvent(new PopStateEvent('popstate'));
  }, path);
}

export async function installWorkbenchMock(page: Page, options: AiMockOptions = {}): Promise<void> {
  await page.evaluate((rawOptions) => {
    return (async () => {
      const browserModule = await import('/src/mocks/browser.ts');
      const msw = await import('/node_modules/.vite/deps/msw.js');
      const ok = (data: unknown, status = 200) =>
        msw.HttpResponse.json(
          { code: 'OK', message: '操作成功', data, request_id: 'sandai-e2e' },
          { status },
        );
      const frame = (event: string, data: unknown) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
      const encoder = new TextEncoder();
      const provider = {
        id: '11',
        org_id: '1',
        name: '验收模型',
        driver: 'openai',
        endpoint: 'https://api.example.com',
        model: 'swe-2.1',
        has_key: true,
        key_last4: '1234',
        status: 1,
        version: 1,
      };
      const state = {
        conversations: [] as Array<Record<string, unknown>>,
        messages: (rawOptions.initialMessages ?? []) as unknown[],
        streamRequests: [] as Array<Record<string, unknown>>,
        createRequests: [] as Array<Record<string, unknown>>,
        streamMode: rawOptions.streamMode ?? 'success',
        seq: 100,
      };
      (window as unknown as { __sandAiE2E?: typeof state }).__sandAiE2E = state;

      const validCard = {
        version: '1.0',
        createSurface: {
          surfaceId: 'surface_e2e',
          catalogId: 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json',
          components: [
            { id: 'root', component: 'Card', child: 'body' },
            { id: 'body', component: 'Column', children: ['title', 'divider', 'summary_row', 'result_list', 'refresh'] },
            { id: 'title', component: 'Text', text: '验收卡片已生成' },
            { id: 'divider', component: 'Divider', axis: 'horizontal' },
            { id: 'summary_row', component: 'Row', children: ['row_text'], justify: 'spaceBetween' },
            { id: 'row_text', component: 'Text', text: '行布局已渲染', variant: 'caption' },
            { id: 'result_list', component: 'List', children: ['list_item_one', 'list_item_two'] },
            { id: 'list_item_one', component: 'Text', text: '列表第一项' },
            { id: 'list_item_two', component: 'Text', text: '列表第二项' },
            {
              id: 'refresh',
              component: 'Button',
              child: 'refresh_label',
              variant: 'primary',
              action: { event: { name: 'refresh', userMessage: '请刷新验收数据', context: { tool: 'law_search' } } },
            },
            { id: 'refresh_label', component: 'Text', text: '刷新验收数据' },
          ],
        },
      };
      const card = rawOptions.card ?? validCard;
      const citationPayload = {
        index: 1,
        title: '验收法规库',
        source_uri: 'https://example.com/law/1',
        snippet: '第一条来源摘要',
        score: 0.98,
        collection_id: '1',
        document_id: '2',
        chunk_id: '3',
        engine: 'database',
      };
      const successBody = () => {
        const citation = rawOptions.includeCitationFrame
          ? frame('citation', { tool_call_id: 'call-1', citations: [citationPayload] })
          : '';
        return (
          frame('delta', { text: '根据验收资料' }) +
          frame('delta', { text: '给出回答[1]。' }) +
          frame('tool_start', { tool: 'law_search', tool_call_id: 'call-1' }) +
          frame('tool_result', {
            tool: 'law_search',
            tool_call_id: 'call-1',
            state: 'succeeded',
            error_code: null,
            output: { count: 1, api_key: 'sk-should-never-render' },
          }) +
          frame('a2ui', card) +
          citation +
          frame('done', { conversation_id: state.conversations[0]?.id ?? '21', usage: { prompt_tokens: 8, completion_tokens: 13 } })
        );
      };
      const saveSuccessfulTurn = (conversationId: string, message: string) => {
        state.messages = [
          {
            id: `assistant-${state.seq}`,
            conversation_id: conversationId,
            org_id: '1',
            actor_id: '2',
            role: 'assistant',
            content: '根据验收资料给出回答[1]。',
            prompt_tokens: 8,
            completion_tokens: 13,
            cost_micros: 0,
            currency: 'USD',
            provider: 'openai',
            model: 'swe-2.1',
            request_id: `assistant-request-${state.seq}`,
            create_time: '2026-12-18 10:01:00',
            citations: [citationPayload],
          },
          {
            id: `user-${state.seq}`,
            conversation_id: conversationId,
            org_id: '1',
            actor_id: '2',
            role: 'user',
            content: message,
            prompt_tokens: 0,
            completion_tokens: 0,
            cost_micros: 0,
            currency: 'USD',
            provider: 'openai',
            model: 'swe-2.1',
            request_id: `user-request-${state.seq}`,
            create_time: '2026-12-18 10:00:30',
          },
        ];
        state.seq += 1;
      };

      browserModule.worker.use(
        msw.http.get('/api/admin/v1/ai/agents', () =>
          ok({
            items: [
              {
                key: 'sandadmin.assistant',
                owner: 'sandadmin',
                title: '沙盒助手',
                description: '验收助手',
                tools: ['knowledge_search'],
                max_tier: 'read',
                model: null,
                knowledge_scopes: [],
              },
            ],
          }),
        ),
        msw.http.get('/api/admin/v1/ai/providers/enabled', () =>
          ok({
            items: [
              {
                id: provider.id,
                name: provider.name,
                driver: provider.driver,
                model: provider.model,
                status: provider.status,
              },
            ],
          }),
        ),
        msw.http.get('/api/admin/v1/ai/conversations', () => ok({ items: state.conversations, next_cursor: null })),
        msw.http.post('/api/admin/v1/ai/conversations', async ({ request }) => {
          const body = (await request.json()) as Record<string, unknown>;
          state.createRequests.push(body);
          state.seq += 1;
          const conversation = {
            id: `conversation-${state.seq}`,
            org_id: '1',
            actor_id: '2',
            provider_id: String(body.provider_id ?? provider.id),
            agent_key: String(body.agent_key ?? 'sandadmin.assistant'),
            title: '',
            version: 1,
            last_message_time: null,
            create_time: '2026-12-18 10:00:00',
            update_time: '2026-12-18 10:00:00',
          };
          state.conversations = [conversation, ...state.conversations];
          state.messages = [];
          return ok(conversation, 201);
        }),
        msw.http.get('/api/admin/v1/ai/conversations/:conversationId/messages', () =>
          ok({ items: state.messages, next_cursor: null }),
        ),
        msw.http.post('/api/admin/v1/ai/conversations/stream', async ({ request }) => {
          const body = (await request.json()) as Record<string, unknown>;
          state.streamRequests.push({
            body,
            idempotencyKey: request.headers.get('idempotency-key') ?? '',
          });
          const conversationId = String(body.conversation_id ?? state.conversations[0]?.id ?? '21');
          const message = String(body.message ?? '');

          if (state.streamMode === 'slow') {
            const stream = new ReadableStream({
              start(controller) {
                controller.enqueue(encoder.encode(frame('delta', { text: '这一段已经开始生成' })));
              },
            });
            return new msw.HttpResponse(stream, {
              status: 200,
              headers: { 'content-type': 'text/event-stream' },
            });
          }

          const isFirstError = state.streamMode === 'errorThenSuccess' && state.streamRequests.length === 1;
          if (isFirstError) {
            return new msw.HttpResponse(frame('error', { message: '验收线路中断，请重试' }), {
              status: 200,
              headers: { 'content-type': 'text/event-stream' },
            });
          }

          saveSuccessfulTurn(conversationId, message);
          const chunks = successBody().match(/event: [\s\S]*?\n\n/g) ?? [];
          const stream = new ReadableStream({
            start(controller) {
              chunks.forEach((chunk, index) => {
                window.setTimeout(() => {
                  controller.enqueue(encoder.encode(chunk));
                  if (index === chunks.length - 1) {
                    controller.close();
                  }
                }, index * 25);
              });
            },
          });
          return new msw.HttpResponse(stream, {
            status: 200,
            headers: { 'content-type': 'text/event-stream' },
          });
        }),
      );
    })();
  }, options);
}

export async function sandAiState(page: Page): Promise<{
  streamRequests: Array<{ body: Record<string, unknown>; idempotencyKey: string }>;
  createRequests: Array<Record<string, unknown>>;
}> {
  return page.evaluate(() => {
    const state = (window as unknown as {
      __sandAiE2E?: {
        streamRequests: Array<{ body: Record<string, unknown>; idempotencyKey: string }>;
        createRequests: Array<Record<string, unknown>>;
      };
    }).__sandAiE2E;
    return {
      streamRequests: state?.streamRequests ?? [],
      createRequests: state?.createRequests ?? [],
    };
  });
}

export function collectFatalPageErrors(page: Page): () => void {
  const errors: string[] = [];
  const onConsole = (message: { type: () => string; text: () => string }): void => {
    if (message.type() === 'error') {
      errors.push(`console.error: ${message.text()}`);
    }
  };
  const onPageError = (error: Error): void => {
    errors.push(`pageerror: ${error.message}`);
  };
  page.on('console', onConsole);
  page.on('pageerror', onPageError);
  return () => {
    page.off('console', onConsole);
    page.off('pageerror', onPageError);
    expect(errors).toEqual([]);
  };
}

export async function openWorkbenchWithMock(
  page: Page,
  viewport: { width: number; height: number },
  options: AiMockOptions = {},
): Promise<() => void> {
  const assertNoErrors = collectFatalPageErrors(page);
  await page.setViewportSize(viewport);
  await loginAsAdmin(page);
  await dismissPopups(page);
  await installWorkbenchMock(page, options);
  await openClientRoute(page, '/ai/workbench');
  await expect(page.getByText('SandAI 对话工作台').last()).toBeVisible();
  await expect(page.getByText('验收模型 · swe-2.1')).toBeVisible();
  return assertNoErrors;
}

export async function installProviderMock(page: Page): Promise<void> {
  await page.evaluate(() => {
    return (async () => {
      const browserModule = await import('/src/mocks/browser.ts');
      const msw = await import('/node_modules/.vite/deps/msw.js');
      const ok = (data: unknown, status = 200) =>
        msw.HttpResponse.json(
          { code: 'OK', message: '操作成功', data, request_id: 'provider-e2e' },
          { status },
        );
      const fail = (status: number, code: string, message: string, fields?: Record<string, string[]>) =>
        msw.HttpResponse.json(
          { code, message, ...(fields ? { fields } : {}), request_id: 'provider-e2e' },
          { status },
        );
      const state = {
        providers: [] as Array<Record<string, unknown>>,
        writes: [] as Array<Record<string, unknown>>,
        seq: 0,
      };
      (window as unknown as { __sandAiProviderE2E?: typeof state }).__sandAiProviderE2E = state;
      const maskedProvider = (body: Record<string, unknown>, existing?: Record<string, unknown>) => {
        const apiKey = typeof body.api_key === 'string' ? body.api_key.trim() : '';
        const keyChanged = apiKey !== '';
        return {
          ...(existing ?? {}),
          id: existing?.id ?? `provider-${state.seq}`,
          org_id: '1',
          name: String(body.name ?? '').trim(),
          driver: String(body.driver ?? 'openai'),
          endpoint: String(body.endpoint ?? '').trim(),
          model: String(body.model ?? '').trim(),
          has_key: true,
          key_last4: keyChanged ? apiKey.slice(-4) : String(existing?.key_last4 ?? ''),
          status: body.status === 2 ? 2 : 1,
          version: typeof existing?.version === 'number' ? existing.version + 1 : 1,
          is_default: body.is_default === true,
          max_tokens: typeof body.max_tokens === 'number' ? body.max_tokens : null,
          timeout_ms: typeof body.timeout_ms === 'number' ? body.timeout_ms : null,
        };
      };

      browserModule.worker.use(
        msw.http.get('/api/admin/v1/ai/providers/enabled', () =>
          ok({
            items: state.providers
              .filter((provider) => provider.status === 1)
              .map((provider) => ({
                id: provider.id,
                name: provider.name,
                driver: provider.driver,
                model: provider.model,
                status: provider.status,
              })),
          }),
        ),
        msw.http.get('/api/admin/v1/ai/providers', () => ok(state.providers)),
        msw.http.post('/api/admin/v1/ai/providers', async ({ request }) => {
          const body = (await request.json()) as Record<string, unknown>;
          state.writes.push({ method: 'POST', body });
          if (!String(body.api_key ?? '').trim()) {
            return fail(422, 'VALIDATION_FAILED', '提交的内容有误，请检查后重试', {
              api_key: ['请填写 API Key'],
            });
          }
          state.seq += 1;
          const provider = maskedProvider(body);
          state.providers = [provider, ...state.providers];
          return ok(provider, 201);
        }),
        msw.http.put('/api/admin/v1/ai/providers/:providerId', async ({ request, params }) => {
          const body = (await request.json()) as Record<string, unknown>;
          state.writes.push({ method: 'PUT', body });
          const current = state.providers.find((provider) => provider.id === params.providerId);
          if (!current) {
            return fail(404, 'NOT_FOUND', '要编辑的服务商不存在或已被删除');
          }
          const provider = maskedProvider(body, current);
          state.providers = state.providers.map((item) => (item.id === provider.id ? provider : item));
          return ok(provider);
        }),
        msw.http.post('/api/admin/v1/ai/providers/:providerId/test', ({ params }) => {
          const current = state.providers.find((provider) => provider.id === params.providerId);
          if (!current) {
            return fail(404, 'NOT_FOUND', '要测试的服务商不存在或已被删除');
          }
          if (String(current.endpoint).includes('bad.example')) {
            return ok({ ok: false, latency_ms: 801, message: '对方服务拒绝连接，请检查地址和 Key', status: 401 });
          }
          return ok({ ok: true, latency_ms: 128, message: '连接成功', status: 200 });
        }),
      );
    })();
  });
}

export async function sandAiProviderWrites(page: Page): Promise<Array<Record<string, unknown>>> {
  return page.evaluate(() => {
    const state = (window as unknown as {
      __sandAiProviderE2E?: { writes?: Array<Record<string, unknown>> };
    }).__sandAiProviderE2E;
    return state?.writes ?? [];
  });
}

export interface ProviderPageSession {
  available: boolean;
  assertNoErrors: () => void;
}

export async function openProvidersWithMock(
  page: Page,
  viewport: { width: number; height: number },
): Promise<ProviderPageSession> {
  const assertNoErrors = collectFatalPageErrors(page);
  await page.setViewportSize(viewport);
  await loginAsAdmin(page);
  await dismissPopups(page);
  await installProviderMock(page);
  await openClientRoute(page, '/system/ai/providers');
  const available = await page
    .getByText('AI 服务商')
    .last()
    .waitFor({ state: 'visible', timeout: 5_000 })
    .then(() => true)
    .catch(() => false);
  return { available, assertNoErrors };
}
