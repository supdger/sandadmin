import '@douyinfe/semi-ui/react19-adapter';

import type { ReactNode } from 'react';

import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { HttpResponse, http } from 'msw';
import { MemoryRouter, useNavigate } from 'react-router';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';

import '@/i18n/i18n';
import { A2UI_CATALOG_ID } from '@/components/a2ui/types';
import { clearToken, setToken } from '@/lib/authToken';
import { server } from '@/mocks/server';
import { LvxuWorkbenchPage } from './LvxuWorkbenchPage';

function ok(data: unknown) {
  return HttpResponse.json({ code: 'OK', message: '操作成功', data, request_id: 'test-lvxu' });
}

function sseFrame(event: string, data: unknown): string {
  return `event: ${event}\ndata: ${JSON.stringify(data)}\n\n`;
}

const statuteCollection = {
  id: 'col-statute',
  scope: 'lvxu:statute',
  name: 'civil_code_example',
  title: '民法典示例',
  engine: 'database',
  status: 1,
  document_count: 3,
  chunk_count: 3,
};

const caseCollection = {
  id: 'col-case',
  scope: 'lvxu:case',
  name: 'case_book_example',
  title: '案卷示例',
  engine: 'database',
  status: 1,
  document_count: 1,
  chunk_count: 1,
};

function conversation(id: string) {
  return {
    id,
    org_id: '1',
    actor_id: '2',
    provider_id: '11',
    agent_key: 'lvxu.case_assistant',
    title: '借款案件咨询',
    version: 1,
    last_message_time: '2026-12-19 10:00:00',
    create_time: '2026-12-19 09:00:00',
    update_time: '2026-12-19 10:00:00',
  };
}

function assistantMessage() {
  return {
    id: '32',
    conversation_id: '21',
    org_id: '1',
    actor_id: '2',
    role: 'assistant',
    content: '诉讼时效一般为三年 [1]',
    prompt_tokens: 3,
    completion_tokens: 5,
    cost_micros: 0,
    currency: 'USD',
    provider: 'openai',
    model: 'swe-2.1',
    request_id: 'r1',
    create_time: '2026-12-19 10:00:00',
    citations: [
      {
        index: 1,
        title: '《中华人民共和国民法典》第一百八十八条',
        source_uri: '/lvxu/statute/civil-188',
        snippet: '向人民法院请求保护民事权利的诉讼时效期间为三年。',
        score: 0.9123,
        collection_id: 'col-statute',
        document_id: 'civil-188',
        chunk_id: 'chunk-1',
        engine: 'database',
      },
    ],
  };
}

function useBaseHandlers(options?: { emptyConversations?: boolean }) {
  const conversations = options?.emptyConversations ? [] : [conversation('21')];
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
            key: 'lvxu.case_assistant',
            owner: 'lvxu',
            title: '律序案件助手',
            description: '案件分析、案卷摘要查询与法规检索',
            tools: ['lvxu_case_lookup', 'knowledge_search'],
            max_tier: 'read',
            model: null,
            knowledge_scopes: ['lvxu:statute', 'lvxu:case'],
          },
        ],
      }),
    ),
    http.get('/api/admin/v1/ai/conversations', () => ok({ items: conversations, next_cursor: null })),
    http.get('/api/admin/v1/ai/conversations/21/messages', () =>
      ok({ items: options?.emptyConversations ? [] : [assistantMessage()], next_cursor: null }),
    ),
    http.get('/api/admin/v1/ai/knowledge/collections', ({ request }) => {
      const scope = new URL(request.url).searchParams.get('scope');
      const items = [statuteCollection, caseCollection].filter((item) => !scope || item.scope === scope);
      return ok({ items });
    }),
  );
}

function renderPage(entry = '/lvxu', before?: ReactNode) {
  const queryClient = new QueryClient({
    defaultOptions: { queries: { retry: false } },
  });
  return render(
    <QueryClientProvider client={queryClient}>
      <MemoryRouter initialEntries={[entry]}>
        {before}
        <LvxuWorkbenchPage />
      </MemoryRouter>
    </QueryClientProvider>,
  );
}

describe('LvxuWorkbenchPage', () => {
  beforeEach(() => {
    setToken('mock-admin-token');
  });

  afterEach(() => {
    clearToken();
  });

  it('检索法条并一键引用，来源角标可展开原文和路径', async () => {
    useBaseHandlers();
    let searchBody: unknown;
    server.use(
      http.post('/api/admin/v1/ai/knowledge/search', async ({ request }) => {
        searchBody = await request.json();
        return ok({
          hits: [
            {
              index: 1,
              title: '《中华人民共和国民法典》第一百八十八条',
              source_uri: '/lvxu/statute/civil-188',
              snippet: '向人民法院请求保护民事权利的诉讼时效期间为三年。',
              score: 0.9123,
              collection_id: 'col-statute',
              document_id: 'civil-188',
              chunk_id: 'chunk-1',
              engine: 'database',
            },
          ],
        });
      }),
    );
    renderPage();

    expect(await screen.findByText('已锁定：律序案件助手')).toBeInTheDocument();
    expect(await screen.findByText('诉讼时效一般为三年 [1]')).toBeInTheDocument();

    await userEvent.type(screen.getByPlaceholderText('例如：诉讼时效、借款利息'), '诉讼时效');
    await userEvent.click(screen.getByRole('button', { name: /检索/ }));

    expect(await screen.findByText('《中华人民共和国民法典》第一百八十八条')).toBeInTheDocument();
    expect(searchBody).toMatchObject({ scope: 'lvxu:statute', query: '诉讼时效', limit: 5 });
    expect(screen.getByText('诉讼时效', { selector: 'mark' })).toBeInTheDocument();

    await userEvent.click(screen.getByRole('button', { name: '引用到对话' }));
    const chatInput = screen.getByPlaceholderText('输入案件问题，Enter 发送，Shift+Enter 换行');
    expect((chatInput as HTMLTextAreaElement).value).toContain('请结合以下来源分析');
    expect((chatInput as HTMLTextAreaElement).value).toContain('/lvxu/statute/civil-188');

    await userEvent.click(screen.getByRole('button', { name: '[1]' }));
    expect(await screen.findByText('法条原文')).toBeInTheDocument();
    expect(screen.getAllByText('/lvxu/statute/civil-188').length).toBeGreaterThan(0);
    expect(screen.getAllByText('向人民法院请求保护民事权利的诉讼时效期间为三年。').length).toBeGreaterThan(0);
  });

  it('切换到案卷后按 lvxu:case 作用域检索', async () => {
    useBaseHandlers();
    let searchBody: unknown;
    server.use(
      http.post('/api/admin/v1/ai/knowledge/search', async ({ request }) => {
        searchBody = await request.json();
        return ok({ hits: [] });
      }),
    );
    renderPage();

    await screen.findByText('已锁定：律序案件助手');
    const scopeSelect = document.querySelector('.semi-select');
    expect(scopeSelect).not.toBeNull();
    await userEvent.click(scopeSelect as HTMLElement);
    await userEvent.click(await screen.findByText('案卷'));
    await userEvent.type(screen.getByPlaceholderText('例如：诉讼时效、借款利息'), '借款利息');
    await userEvent.click(screen.getByRole('button', { name: /检索/ }));

    await waitFor(() => expect(searchBody).toMatchObject({ scope: 'lvxu:case', query: '借款利息', limit: 5 }));
  });

  it('从案件管理跳入时自动带出案号上下文', async () => {
    useBaseHandlers();
    renderPage(`/lvxu?case_no=${encodeURIComponent('（2026）鲁0202民初1001号')}`);

    const caseInput = await screen.findByPlaceholderText('例如：（2026）鲁0202民初1001号');
    expect(caseInput).toHaveValue('（2026）鲁0202民初1001号');
  });

  it('新的案号链接会替换已打开页面里的旧案号', async () => {
    useBaseHandlers();
    function JumpButton() {
      const navigate = useNavigate();
      return <button type="button" onClick={() => navigate(`/lvxu?case_no=${encodeURIComponent('（2026）鲁0202民初1002号')}`)}>jump</button>;
    }
    const user = userEvent.setup();
    renderPage(`/lvxu?case_no=${encodeURIComponent('（2026）鲁0202民初1001号')}`, <JumpButton />);

    const caseInput = await screen.findByPlaceholderText('例如：（2026）鲁0202民初1001号');
    expect(caseInput).toHaveValue('（2026）鲁0202民初1001号');
    await user.click(screen.getByRole('button', { name: 'jump' }));
    expect(caseInput).toHaveValue('（2026）鲁0202民初1002号');
  });

  it('案号一键提问会自动建 locked 会话并展示脱敏案卷摘要与 A2UI 卡片', async () => {
    useBaseHandlers({ emptyConversations: true });
    let createBody: unknown;
    let streamBody: unknown;
    server.use(
      http.post('/api/admin/v1/ai/conversations', async ({ request }) => {
        createBody = await request.json();
        return ok(conversation('99'));
      }),
      http.get('/api/admin/v1/ai/conversations/99/messages', () => ok({ items: [], next_cursor: null })),
      http.post('/api/admin/v1/ai/conversations/stream', async ({ request }) => {
        streamBody = await request.json();
        const card = {
          version: '1.0',
          createSurface: {
            surfaceId: 'lvxu-case-card',
            catalogId: A2UI_CATALOG_ID,
            components: [
              { id: 'root', component: 'Card', child: 'body' },
              { id: 'body', component: 'Column', children: ['title'] },
              { id: 'title', component: 'Text', text: '案卷卡片' },
            ],
          },
        };
        const body =
          sseFrame('delta', { text: '已查到案卷。' }) +
          sseFrame('tool_start', { tool: 'lvxu_case_lookup', tool_call_id: 'case-call-1' }) +
          sseFrame('tool_result', {
            tool: 'lvxu_case_lookup',
            tool_call_id: 'case-call-1',
            state: 'succeeded',
            error_code: null,
            output: {
              case_no: '（2026）鲁0202民初1001号',
              found: true,
              title: '民间借贷纠纷',
              party_name: '张三',
              summary: '双方对还款期限与利息约定存在争议。',
              stage: 'trial',
            },
          }) +
          sseFrame('a2ui', card) +
          sseFrame('done', {
            conversation_id: '99',
            agent_key: 'lvxu.case_assistant',
            usage: { prompt_tokens: 3, completion_tokens: 4 },
          });
        return new HttpResponse(body, { headers: { 'content-type': 'text/event-stream' } });
      }),
    );
    renderPage();

    const caseInput = await screen.findByPlaceholderText('例如：（2026）鲁0202民初1001号');
    await waitFor(() => expect(caseInput).toBeEnabled());
    await userEvent.type(caseInput, '（2026）鲁0202民初1001号');
    await userEvent.click(screen.getByRole('button', { name: '一键提问' }));

    await waitFor(() => expect(createBody).toMatchObject({ provider_id: '11', agent_key: 'lvxu.case_assistant' }));
    await waitFor(() =>
      expect(streamBody).toMatchObject({
        conversation_id: '99',
        message: '请查询案号（2026）鲁0202民初1001号的案卷摘要，并结合相关法规给出简要分析。',
      }),
    );
    expect(await screen.findByText('案卷卡片')).toBeInTheDocument();

    expect(await screen.findByText('案卷查询（1）')).toBeInTheDocument();
    expect(await screen.findByText('民间借贷纠纷')).toBeInTheDocument();
    expect(screen.getByText('双方对还款期限与利息约定存在争议。')).toBeInTheDocument();
    expect(screen.getByText('敏感信息已脱敏')).toBeInTheDocument();
    expect(screen.queryByText('张三')).not.toBeInTheDocument();
  });
});
