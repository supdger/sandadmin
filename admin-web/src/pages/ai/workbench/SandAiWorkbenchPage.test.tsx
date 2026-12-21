import '@douyinfe/semi-ui/react19-adapter';

import { Modal } from '@douyinfe/semi-ui';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { A2UI_CATALOG_ID } from '@/components/a2ui/types';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { SandAiWorkbenchPage } from './SandAiWorkbenchPage';

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-ai' });
}

function sseFrame(event: string, data: unknown): string {
  return `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
}

function useWorkbenchHandlers(extraMessages: () => unknown[] = () => []) {
  server.use(
    http.get('/api/admin/v1/ai/providers/enabled', () =>
      ok({
        items: [
          {
            id: '11',
            name: 'OpenAI 主模型',
            driver: 'openai',
            model: 'swe-2.1',
            status: 1,
          },
        ],
      }),
    ),
    http.get('/api/admin/v1/ai/agents', () =>
      ok({
        items: [
          {
            key: 'sandadmin.assistant',
            owner: 'sandadmin',
            title: '内置助手',
            description: '宿主默认助手',
            tools: ['knowledge_search'],
            max_tier: 'read',
            model: null,
            knowledge_scopes: ['system'],
          },
          {
            key: 'demo.assistant',
            owner: 'demo',
            title: '示例助手',
            description: '示例扩展助手',
            tools: ['demo_item_lookup'],
            max_tier: 'read',
            model: null,
            knowledge_scopes: ['demo'],
          },
        ],
      }),
    ),
    http.get('/api/admin/v1/ai/conversations', () =>
      ok({
        items: [
          {
            id: '21',
            org_id: '1',
            actor_id: '2',
            provider_id: '11',
            agent_key: 'sandadmin.assistant',
            title: '产品问题',
            version: 1,
            last_message_time: '2026-12-18 10:00:00',
            create_time: '2026-12-18 09:00:00',
            update_time: '2026-12-18 10:00:00',
          },
        ],
        next_cursor: null,
      }),
    ),
    http.get('/api/admin/v1/ai/conversations/21/messages', () =>
      ok({
        items: [
          ...extraMessages(),
          {
            id: '32',
            conversation_id: '21',
            org_id: '1',
            actor_id: '2',
            role: 'assistant',
            content: '这是**加粗**回答',
            prompt_tokens: 3,
            completion_tokens: 5,
            cost_micros: 0,
            currency: 'USD',
            provider: 'openai',
            model: 'swe-2.1',
            request_id: 'r1',
            create_time: '2026-12-18 10:00:00',
            citations: [
              {
                index: 1,
                title: '示例手册库',
                source_uri: 'https://example.com/law/1',
                snippet: '相关法规第一条摘要',
                score: 0.9123,
                collection_id: '1',
                document_id: '2',
                chunk_id: '3',
                engine: 'database',
              },
            ],
          },
          {
            id: '31',
            conversation_id: '21',
            org_id: '1',
            actor_id: '2',
            role: 'user',
            content: '你好',
            prompt_tokens: 0,
            completion_tokens: 0,
            cost_micros: 0,
            currency: 'USD',
            provider: 'openai',
            model: 'swe-2.1',
            request_id: 'r0',
            create_time: '2026-12-18 09:59:00',
          },
        ],
        next_cursor: null,
      }),
    ),
  );
}

function renderPage() {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={['/ai/workbench']}>
        <SandAiWorkbenchPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('SandAiWorkbenchPage', () => {
  beforeEach(() => {
    setToken('mock-admin-token');
  });

  afterEach(() => {
    clearToken();
    window.localStorage.clear();
    Modal.destroyAll();
    document.querySelectorAll('.semi-modal-confirm').forEach((node) => node.remove());
    document.body.style.overflow = '';
    document.body.style.width = '';
  });

  it('展示会话、Markdown 消息和知识来源', async () => {
    useWorkbenchHandlers();
    renderPage();

    expect(await screen.findByText('产品问题')).toBeInTheDocument();
    expect(await screen.findByText('你好')).toBeInTheDocument();
    expect(await screen.findByText('加粗')).toBeInTheDocument();
    const fold = screen.getByText('知识来源（1）');
    expect(fold).toBeInTheDocument();
    await userEvent.click(fold);
    expect(await screen.findByText('示例手册库')).toBeInTheDocument();
    expect(screen.getByText('相关法规第一条摘要')).toBeInTheDocument();
    expect(screen.getByText('相关度 0.91')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'https://example.com/law/1' })).toBeInTheDocument();
    expect(screen.getByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行')).toBeInTheDocument();
  });

  it('发送后展示流式文字、工具进度、A2UI 卡片和 Token 用量', async () => {
    let savedMessages: unknown[] = [];
    useWorkbenchHandlers(() => savedMessages);
    let streamBody: unknown;
    server.use(
      http.post('/api/admin/v1/ai/conversations/stream', async ({ request }) => {
        streamBody = await request.json();
        const card = {
          version: '1.0',
          createSurface: {
            surfaceId: 'surface_stream',
            catalogId: A2UI_CATALOG_ID,
            components: [
              { id: 'root', component: 'Card', child: 'body' },
              { id: 'body', component: 'Column', children: ['title', 'refresh'] },
              { id: 'title', component: 'Text', text: '检索完成' },
              {
                id: 'refresh',
                component: 'Button',
                child: 'refresh_label',
                action: { event: { name: 'refresh', context: { tool: 'law_search' } } },
              },
              { id: 'refresh_label', component: 'Text', text: '重新查询' },
            ],
          },
        };
        const body =
          sseFrame('delta', { text: '这是' }) +
          sseFrame('delta', { text: '流式回答' }) +
          sseFrame('tool_start', { tool: 'law_search', tool_call_id: 'call-1' }) +
          sseFrame('tool_result', {
            tool: 'law_search',
            tool_call_id: 'call-1',
            state: 'succeeded',
            error_code: null,
            output: { count: 1 },
          }) +
          sseFrame('citation', {
            tool_call_id: 'call-1',
            citations: [
              {
                index: 1,
                title: '流式法规来源',
                source_uri: 'https://example.com/law/stream',
                snippet: '流式检索摘要',
                score: 0.8765,
                collection_id: '1',
                document_id: '8',
                chunk_id: '9',
                engine: 'database',
              },
            ],
          }) +
          sseFrame('a2ui', card) +
          sseFrame('done', {
            conversation_id: '21',
            agent_key: 'sandadmin.assistant',
            usage: { prompt_tokens: 3, completion_tokens: 4 },
            citations: [
              {
                index: 1,
                title: '流式法规来源',
                source_uri: 'https://example.com/law/stream',
                snippet: '流式检索摘要',
                score: 0.8765,
                collection_id: '1',
                document_id: '8',
                chunk_id: '9',
                engine: 'database',
              },
            ],
          });
        savedMessages = [
          {
            id: '34',
            conversation_id: '21',
            org_id: '1',
            actor_id: '2',
            role: 'assistant',
            content: '这是流式回答',
            prompt_tokens: 3,
            completion_tokens: 4,
            cost_micros: 0,
            currency: 'USD',
            provider: 'openai',
            model: 'swe-2.1',
            request_id: 'r2',
            create_time: '2026-12-18 10:01:00',
            citations: [
              {
                index: 1,
                title: '流式法规来源',
                source_uri: 'https://example.com/law/stream',
                snippet: '流式检索摘要',
                score: 0.8765,
                collection_id: '1',
                document_id: '8',
                chunk_id: '9',
                engine: 'database',
              },
            ],
          },
          {
            id: '33',
            conversation_id: '21',
            org_id: '1',
            actor_id: '2',
            role: 'user',
            content: '查一下',
            prompt_tokens: 0,
            completion_tokens: 0,
            cost_micros: 0,
            currency: 'USD',
            provider: 'openai',
            model: 'swe-2.1',
            request_id: 'r2',
            create_time: '2026-12-18 10:00:30',
          },
        ];
        return new HttpResponse(body, { headers: { 'content-type': 'text/event-stream' } });
      }),
    );
    renderPage();

    const input = await screen.findByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行');
    await screen.findByText('产品问题');
    await waitFor(() => expect(input).toBeEnabled());
    await userEvent.type(input, '查一下{enter}');

    expect(await screen.findByText('查一下')).toBeInTheDocument();
    await waitFor(() => expect(screen.getAllByText('这是流式回答')).toHaveLength(1));
    await userEvent.click(screen.getByText('工具调用（1）'));
    expect(await screen.findByText('law_search')).toBeInTheDocument();
    expect(screen.getByText('检索完成')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: '重新查询' })).toBeInTheDocument();
    expect(screen.getByText('输入 3 / 输出 4 tokens')).toBeInTheDocument();
    expect(screen.getAllByText('知识来源（1）').length).toBeGreaterThanOrEqual(2);
    expect(streamBody).toMatchObject({ conversation_id: '21', message: '查一下' });

    await userEvent.type(input, '还没发送');
    await userEvent.click(screen.getByRole('button', { name: '重新查询' }));
    await waitFor(() =>
      expect(streamBody).toMatchObject({
        message: '请根据刚才的卡片重新查询',
        action_context: { name: 'refresh', surface_id: 'surface_stream', context: { tool: 'law_search' } },
      }),
    );
    expect(input).toHaveValue('还没发送');
  });

  it('切换领域 Agent 后新会话携带对应 agent_key', async () => {
    useWorkbenchHandlers();
    let createBody: unknown;
    server.use(
      http.post('/api/admin/v1/ai/conversations', async ({ request }) => {
        createBody = await request.json();
        return ok({
          id: '22',
          org_id: '1',
          actor_id: '2',
          provider_id: '11',
          agent_key: 'demo.assistant',
          title: '新会话',
          version: 1,
          last_message_time: null,
          create_time: '2026-12-18 10:02:00',
          update_time: '2026-12-18 10:02:00',
        });
      }),
    );
    renderPage();

    await screen.findByText('产品问题');
    const selects = document.querySelectorAll('.semi-select');
    expect(selects.length).toBeGreaterThanOrEqual(2);
    await userEvent.click(selects[1]);
    await userEvent.click(await screen.findByText('示例助手 · demo'));
    const createButton = screen.getByRole('button', { name: /新会话/ });
    await waitFor(() => expect(createButton).toBeEnabled());
    await userEvent.click(createButton);

    await waitFor(() => expect(createBody).toMatchObject({ provider_id: '11', agent_key: 'demo.assistant' }));
  });

  it('没有对话权限时隐藏写操作并禁用输入', async () => {
    setToken('mock-viewer-token');
    useWorkbenchHandlers();
    renderPage();

    expect(await screen.findByText('产品问题')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行')).toBeDisabled());
    expect(screen.getByText('当前账号没有发起对话的权限')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '重命名' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: '删除' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: /新会话/ })).toBeDisabled();
  });

  it('引用来源可打开完整切片原文并显示所属知识库', async () => {
    useWorkbenchHandlers();
    renderPage();

    await screen.findByText('产品问题');
    await userEvent.click(await screen.findByText('知识来源（1）'));
    await userEvent.click(await screen.findByRole('button', { name: '查看原文' }));

    expect(await screen.findByText('引用切片原文')).toBeInTheDocument();
    expect(await screen.findByText(/这是命中切片的完整原文/)).toBeInTheDocument();
    expect(screen.getByText(/示例产品手册库/)).toBeInTheDocument();
  });

  it('没有启用模型供应商时展示一步引导', async () => {
    useWorkbenchHandlers();
    server.use(
      http.get('/api/admin/v1/ai/providers/enabled', () => ok({ items: [] })),
    );
    renderPage();

    expect(await screen.findByText('先配置一个模型供应商')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: /去配置模型供应商/ })).toBeInTheDocument();
  });

  it('切换会话加载历史消息，刷新后保留当前会话', async () => {
    useWorkbenchHandlers();
    server.use(
      http.get('/api/admin/v1/ai/conversations', () =>
        ok({
          items: [
            {
              id: '21',
              org_id: '1',
              actor_id: '2',
              provider_id: '11',
              agent_key: 'sandadmin.assistant',
              title: '产品问题',
              version: 1,
              last_message_time: '2026-12-18 10:00:00',
              create_time: '2026-12-18 09:00:00',
              update_time: '2026-12-18 10:00:00',
            },
            {
              id: '22',
              org_id: '1',
              actor_id: '2',
              provider_id: '11',
              agent_key: 'sandadmin.assistant',
              title: '研发问题',
              version: 1,
              last_message_time: '2026-12-18 11:00:00',
              create_time: '2026-12-18 10:30:00',
              update_time: '2026-12-18 11:00:00',
            },
          ],
          next_cursor: null,
        }),
      ),
      http.get('/api/admin/v1/ai/conversations/22/messages', () =>
        ok({
          items: [
            {
              id: '42',
              conversation_id: '22',
              org_id: '1',
              actor_id: '2',
              role: 'assistant',
              content: '第二条历史回答',
              prompt_tokens: 1,
              completion_tokens: 2,
              cost_micros: 0,
              currency: 'USD',
              provider: 'openai',
              model: 'swe-2.1',
              request_id: 'r22',
              create_time: '2026-12-18 11:00:00',
            },
          ],
          next_cursor: null,
        }),
      ),
    );
    const first = renderPage();

    await userEvent.click(await screen.findByText('研发问题'));
    expect(await screen.findByText('第二条历史回答')).toBeInTheDocument();
    expect(window.localStorage.getItem('sandai.workbench.conversationId')).toBe('22');

    first.unmount();
    renderPage();
    expect(await screen.findByText('第二条历史回答')).toBeInTheDocument();
  });

  it('重命名需要保存，删除前有明确确认', async () => {
    useWorkbenchHandlers();
    let renameBody: unknown;
    let deleteCalled = false;
    server.use(
      http.put('/api/admin/v1/ai/conversations/21', async ({ request }) => {
        renameBody = await request.json();
        return ok({
          id: '21',
          org_id: '1',
          actor_id: '2',
          provider_id: '11',
          agent_key: 'sandadmin.assistant',
          title: '新的会话名',
          version: 2,
          last_message_time: '2026-12-18 10:00:00',
          create_time: '2026-12-18 09:00:00',
          update_time: '2026-12-18 10:00:00',
        });
      }),
      http.delete('/api/admin/v1/ai/conversations/21', () => {
        deleteCalled = true;
        return ok({});
      }),
    );
    renderPage();

    await screen.findByText('产品问题');
    await userEvent.click(screen.getByRole('button', { name: '重命名' }));
    const input = await screen.findByDisplayValue('产品问题');
    await userEvent.clear(input);
    await userEvent.type(input, '新的会话名');
    await userEvent.click(screen.getByText('保存'));
    await waitFor(() => expect(renameBody).toMatchObject({ title: '新的会话名', version: 1 }));

    await userEvent.click(screen.getByRole('button', { name: '删除' }));
    expect(await screen.findByText('删除这个会话？')).toBeInTheDocument();
    expect(screen.getByText('删除后不能再打开这段对话。')).toBeInTheDocument();
    await userEvent.click(screen.getByText('删除'));
    await waitFor(() => expect(deleteCalled).toBe(true));
  });

  it('供应商异常时显示中文错误，点重试上一问会原样重发', async () => {
    useWorkbenchHandlers();
    let attempts = 0;
    server.use(
      http.post('/api/admin/v1/ai/conversations/stream', () => {
        attempts += 1;
        if (attempts === 1) {
          return HttpResponse.json(
            { code: 'AI_UPSTREAM', message: '模型供应商暂时不可用', request_id: 'test-ai-error' },
            { status: 502 },
          );
        }
        return new HttpResponse(
          sseFrame('delta', { text: '重试后的回答' }) +
            sseFrame('done', { conversation_id: '21', agent_key: 'sandadmin.assistant', usage: { prompt_tokens: 1, completion_tokens: 2 } }),
          { headers: { 'content-type': 'text/event-stream' } },
        );
      }),
    );
    renderPage();

    const input = await screen.findByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行');
    await screen.findByText('产品问题');
    await waitFor(() => expect(input).toBeEnabled());
    await userEvent.type(input, '帮我查一下{enter}');

    expect(await screen.findByText('模型供应商暂时不可用')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: '重试上一问' })).toBeEnabled());
    await userEvent.click(screen.getByRole('button', { name: '重试上一问' }));

    await waitFor(() => expect(attempts).toBe(2));
  });

  it('流式输出期间可以停止生成', async () => {
    useWorkbenchHandlers();
    server.use(
      http.post('/api/admin/v1/ai/conversations/stream', async () => {
        await new Promise((resolve) => setTimeout(resolve, 600));
        return new HttpResponse(sseFrame('delta', { text: '不该继续生成' }), {
          headers: { 'content-type': 'text/event-stream' },
        });
      }),
    );
    renderPage();

    const input = await screen.findByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行');
    await screen.findByText('产品问题');
    await waitFor(() => expect(input).toBeEnabled());
    await userEvent.type(input, '写长一点{enter}');
    await userEvent.click(await screen.findByRole('button', { name: /停止生成/ }));

    expect(await screen.findByText('已停止生成')).toBeInTheDocument();
  });

  it('A2UI 卡片异常时降级为可读提示', async () => {
    useWorkbenchHandlers();
    server.use(
      http.post('/api/admin/v1/ai/conversations/stream', () =>
        new HttpResponse(
          sseFrame('a2ui', { version: '1.0' }) +
            sseFrame('done', { conversation_id: '21', agent_key: 'sandadmin.assistant', usage: { prompt_tokens: 1, completion_tokens: 1 } }),
          { headers: { 'content-type': 'text/event-stream' } },
        ),
      ),
    );
    renderPage();

    const input = await screen.findByPlaceholderText('输入消息，Enter 发送，Shift+Enter 换行');
    await screen.findByText('产品问题');
    await waitFor(() => expect(input).toBeEnabled());
    await userEvent.type(input, '给我看卡片{enter}');

    expect(await screen.findByText('一张交互卡片没有通过安全检查，已拦截')).toBeInTheDocument();
  });

});
