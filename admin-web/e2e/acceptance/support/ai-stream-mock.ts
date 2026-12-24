import type { Page } from '@playwright/test';

import { isRealAcceptance } from './env';

export interface AiAcceptanceState {
  streamRequests: Array<{ body: Record<string, unknown>; idempotencyKey: string }>;
  createRequests: Array<Record<string, unknown>>;
}

/** 给 dev+MSW 环境补 sand-ai 流式验收端点；真实环境直接打真实插件。 */
export async function installAiStreamMock(page: Page): Promise<void> {
  if (isRealAcceptance) {
    return;
  }
  await page.evaluate(() => {
    return (async () => {
      // @ts-expect-error Vite 只在浏览器运行时解析这个绝对开发路径
      const browserModule = await import('/src/mocks/browser.ts');
      // @ts-expect-error Vite 只在浏览器运行时解析这个依赖预构建路径
      const msw = await import('/node_modules/.vite/deps/msw.js');
      type ResolverContext = { request: Request; params: Record<string, string | string[]> };
      type Resolver = (context: ResolverContext) => unknown;
      type HttpMethod = (path: string, resolver: Resolver) => unknown;
      const http = msw.http as unknown as Record<'get' | 'post', HttpMethod>;
      const response = msw.HttpResponse as unknown as {
        json: (body: unknown, init?: { status?: number }) => unknown;
        new (body?: BodyInit | null, init?: ResponseInit): unknown;
      };
      const ok = (data: unknown, status = 200) =>
        response.json({ code: 'OK', message: '操作成功', data, request_id: 'acceptance-ai' }, { status });
      const frame = (event: string, data: unknown) => `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
      const encoder = new TextEncoder();
      const state = {
        conversations: [] as Array<Record<string, unknown>>,
        messages: [] as Array<Record<string, unknown>>,
        streamRequests: [] as Array<{ body: Record<string, unknown>; idempotencyKey: string }>,
        createRequests: [] as Array<Record<string, unknown>>,
        seq: 100,
      };
      (window as unknown as { __sandAcceptanceAi?: typeof state }).__sandAcceptanceAi = state;

      const card = {
        version: '1.0',
        createSurface: {
          surfaceId: 'surface_acceptance',
          catalogId: 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json',
          components: [
            { id: 'root', component: 'Card', child: 'body' },
            { id: 'body', component: 'Column', children: ['title', 'summary_row', 'refresh'] },
            { id: 'title', component: 'Text', text: '验收卡片已生成' },
            { id: 'summary_row', component: 'Row', children: ['row_text'], justify: 'spaceBetween' },
            { id: 'row_text', component: 'Text', text: '行布局已渲染', variant: 'caption' },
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

      const saveSuccessfulTurn = (conversationId: string, message: string) => {
        state.messages = [
          {
            id: `assistant-${state.seq}`,
            conversation_id: conversationId,
            role: 'assistant',
            content: '根据验收资料给出回答[1]。',
            prompt_tokens: 8,
            completion_tokens: 13,
            create_time: '2026-12-18 10:01:00',
          },
          {
            id: `user-${state.seq}`,
            conversation_id: conversationId,
            role: 'user',
            content: message,
            prompt_tokens: 0,
            completion_tokens: 0,
            create_time: '2026-12-18 10:00:30',
          },
        ];
        state.seq += 1;
      };

      browserModule.worker.use(
        http.get('/api/admin/v1/ai/agents', () =>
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
        http.get('/api/admin/v1/ai/providers/enabled', () =>
          ok({
            items: [
              { id: '11', name: '验收模型', driver: 'openai', model: 'swe-2.1', status: 1 },
            ],
          }),
        ),
        http.get('/api/admin/v1/ai/conversations', () => ok({ items: state.conversations, next_cursor: null })),
        http.post('/api/admin/v1/ai/conversations', async ({ request }) => {
          const body = (await request.json()) as Record<string, unknown>;
          state.createRequests.push(body);
          state.seq += 1;
          const conversation = {
            id: `conversation-${state.seq}`,
            provider_id: String(body.provider_id ?? '11'),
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
        http.get('/api/admin/v1/ai/conversations/:conversationId/messages', () =>
          ok({ items: state.messages, next_cursor: null }),
        ),
        http.post('/api/admin/v1/ai/conversations/stream', async ({ request }) => {
          const body = (await request.json()) as Record<string, unknown>;
          state.streamRequests.push({
            body,
            idempotencyKey: request.headers.get('idempotency-key') ?? '',
          });
          const conversationId = String(body.conversation_id ?? state.conversations[0]?.id ?? '21');
          const message = String(body.message ?? '');
          saveSuccessfulTurn(conversationId, message);
          const bodyText =
            frame('delta', { text: '根据验收资料' }) +
            frame('delta', { text: '给出回答[1]。' }) +
            frame('a2ui', card) +
            frame('done', { conversation_id: conversationId, usage: { prompt_tokens: 8, completion_tokens: 13 } });
          const chunks = bodyText.match(/event: [\s\S]*?\n\n/g) ?? [];
          const stream = new ReadableStream({
            start(controller) {
              chunks.forEach((chunk, index) => {
                window.setTimeout(() => {
                  controller.enqueue(encoder.encode(chunk));
                  if (index === chunks.length - 1) controller.close();
                }, index * 20);
              });
            },
          });
          return new response(stream, {
            status: 200,
            headers: { 'content-type': 'text/event-stream' },
          });
        }),
      );
    })();
  });
}

export async function aiAcceptanceState(page: Page): Promise<AiAcceptanceState> {
  return page.evaluate(() => {
    const state = (window as unknown as { __sandAcceptanceAi?: AiAcceptanceState }).__sandAcceptanceAi;
    return {
      streamRequests: state?.streamRequests ?? [],
      createRequests: state?.createRequests ?? [],
    };
  });
}
