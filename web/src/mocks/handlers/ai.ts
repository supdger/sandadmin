import type { HttpHandler } from 'msw';
import { http, HttpResponse } from 'msw';

import type { SandAiConversation, SandAiMessage } from '@/api/v1/ai';
import { A2UI_CATALOG_ID } from '@/components/a2ui/types';
import { okV1, queryPage, requirePermission, v1Base } from './_v1';

const conversations: SandAiConversation[] = [
  {
    id: 'conv-1',
    title: '运维排查',
    state: 'active',
    message_count: 1,
    update_time: '2026-12-08T10:00:00Z',
    create_time: '2026-12-08T09:55:00Z',
  },
];

const messages: SandAiMessage[] = [
  {
    id: 'message-1',
    conversation_id: 'conv-1',
    role: 'assistant',
    content: '你好，我可以帮你查看任务、配置和插件状态。',
    a2ui_surface_id: null,
    tool_calls: [],
    create_time: '2026-12-08T10:00:00Z',
  },
];

export default [
  http.get(`${v1Base}/ai/conversations`, ({ request }) => {
    const auth = requirePermission(request, 'ai:studio:index');
    if ('response' in auth) return auth.response;
    const { page, page_size } = queryPage(new URL(request.url));
    const start = (page - 1) * page_size;
    return okV1({ items: conversations.slice(start, start + page_size), total: conversations.length, page, page_size });
  }),
  http.post(`${v1Base}/ai/conversations`, ({ request }) => {
    const auth = requirePermission(request, 'ai:studio:index');
    if ('response' in auth) return auth.response;
    const item: SandAiConversation = {
      id: `conv-${conversations.length + 1}`,
      title: '新会话',
      state: 'active',
      message_count: 0,
      update_time: new Date().toISOString(),
      create_time: new Date().toISOString(),
    };
    conversations.unshift(item);
    return okV1(item, { status: 201 });
  }),
  http.get(`${v1Base}/ai/conversations/:conversationId/messages`, ({ request, params }) => {
    const auth = requirePermission(request, 'ai:studio:index');
    if ('response' in auth) return auth.response;
    return okV1({ items: messages.filter((item) => item.conversation_id === params.conversationId) });
  }),
  http.post(`${v1Base}/ai/conversations/:conversationId/context/clear`, ({ request }) => {
    const auth = requirePermission(request, 'ai:studio:clear');
    if ('response' in auth) return auth.response;
    return okV1({});
  }),
  http.post(`${v1Base}/ai/conversations/:conversationId/actions`, ({ request }) => {
    const auth = requirePermission(request, 'ai:studio:index');
    if ('response' in auth) return auth.response;
    return okV1({});
  }),
  http.post(`${v1Base}/ai/conversations/:conversationId/messages/stream`, async ({ request }) => {
    const auth = requirePermission(request, 'ai:studio:index');
    if ('response' in auth) return auth.response;
    const payload = (await request.json()) as { content?: string };
    const wantsAttackProbe = payload.content?.includes('[xss]') === true;
    const surface = {
      version: '1.0',
      createSurface: {
        surfaceId: wantsAttackProbe ? 'mock_attack_card' : 'mock_card',
        catalogId: A2UI_CATALOG_ID,
        components: wantsAttackProbe
          ? [
              { id: 'root', component: 'Column', children: ['safeText', 'attack'] },
              { id: 'safeText', component: 'Text', text: '<img src=x onerror=window.__a2uiXss=1>' },
              {
                id: 'attack',
                component: 'Button',
                text: '恶意按钮',
                innerHTML: '<script>window.__a2uiXss=1</script>',
                onClick: 'window.__a2uiXss=1',
                action: { functionCall: { '@call': 'openUrl', args: { url: 'javascript:window.__a2uiXss=1' } } },
              },
            ]
          : [
              { id: 'root', component: 'Column', children: ['text', 'button'] },
              { id: 'text', component: 'Text', text: '要重新排队这条死信吗？' },
              { id: 'button', component: 'Button', text: '重新排队', action: { event: { name: 'retry_task' } } },
            ],
        dataModel: {},
      },
    };
    const body = [
      JSON.stringify({ type: 'delta', text: wantsAttackProbe ? '我发现了一段需要拦截的卡片。' : '我先看了一下这条任务。' }),
      JSON.stringify(surface),
      JSON.stringify({ type: 'tool_call', tool_call: { id: 'tool-1', name: 'task.read', state: 'succeeded', summary: '读取任务详情', detail: null, create_time: '2026-12-08T10:01:00Z', finish_time: '2026-12-08T10:01:01Z' } }),
      JSON.stringify({ type: 'done', message: null }),
    ].join('\n');
    return new HttpResponse(`${body}\n`, { headers: { 'content-type': 'application/x-ndjson' } });
  }),
] satisfies HttpHandler[];
