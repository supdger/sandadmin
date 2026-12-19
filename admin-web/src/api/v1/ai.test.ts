import { afterEach, describe, expect, it, vi } from 'vitest';

import {
  createAiConversation,
  listAiAgents,
  listAiKnowledgeCollections,
  parseAiStreamEvent,
  searchAiKnowledge,
  streamAiConversation,
} from './ai';

const citation = {
  index: 1,
  title: '买卖合同纠纷',
  source_uri: 'https://example.com/law/1',
  snippet: '相关法规摘要',
  score: 0.9123,
  collection_id: '1',
  document_id: '2',
  chunk_id: '3',
  engine: 'database',
};

function ok(data: unknown): Response {
  return new Response(JSON.stringify({ code: 'OK', message: '操作成功', data, request_id: 'test-ai' }), {
    status: 200,
    headers: { 'content-type': 'application/json' },
  });
}

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('parseAiStreamEvent', () => {
  it('解析 delta、工具进度、引用帧和 done 用量', () => {
    expect(parseAiStreamEvent({ event: 'delta', data: '{"text":"你好"}' })).toEqual({ type: 'delta', text: '你好' });
    expect(parseAiStreamEvent({ event: 'tool_start', data: '{"tool":"search","tool_call_id":"1"}' })).toEqual({
      type: 'tool_start',
      tool: 'search',
      tool_call_id: '1',
    });
    expect(parseAiStreamEvent({ event: 'tool_result', data: '{"tool":"search","tool_call_id":"1","state":"succeeded","error_code":null,"output":{"count":2}}' })).toEqual({
      type: 'tool_result',
      tool: 'search',
      tool_call_id: '1',
      state: 'succeeded',
      error_code: null,
      output: { count: 2 },
    });
    expect(parseAiStreamEvent({ event: 'citation', data: JSON.stringify({ tool_call_id: '1', citations: [citation] }) })).toEqual({
      type: 'citation',
      tool_call_id: '1',
      citations: [citation],
    });
    expect(
      parseAiStreamEvent({
        event: 'done',
        data: JSON.stringify({ conversation_id: '7', agent_key: 'lvxu.case_assistant', usage: { prompt_tokens: 3, completion_tokens: 4 }, citations: [citation] }),
      }),
    ).toEqual({
      type: 'done',
      conversation_id: '7',
      agent_key: 'lvxu.case_assistant',
      usage: { prompt_tokens: 3, completion_tokens: 4 },
      citations: [citation],
    });
  });

  it('解析 error 与 a2ui 信封', () => {
    expect(parseAiStreamEvent({ event: 'error', data: '{"kind":"timeout","message":"超时了","status":0}' })).toEqual({
      type: 'error',
      kind: 'timeout',
      message: '超时了',
      status: 0,
    });
    expect(parseAiStreamEvent({ event: 'a2ui', data: '{"version":"1.0","createSurface":{"surfaceId":"s"}}' })).toEqual({
      type: 'a2ui',
      payload: { version: '1.0', createSurface: { surfaceId: 's' } },
    });
  });

  it('坏 JSON、未知事件和缺字段都安全忽略', () => {
    expect(parseAiStreamEvent({ event: 'delta', data: 'not-json' })).toBeNull();
    expect(parseAiStreamEvent({ event: 'delta', data: '{"other":1}' })).toBeNull();
    expect(parseAiStreamEvent({ event: 'citation', data: '{"citations":[{"title":"缺字段"}]}' })).toBeNull();
    expect(parseAiStreamEvent({ event: 'unknown', data: '{"text":"x"}' })).toBeNull();
  });
});

describe('streamAiConversation', () => {
  it('从 SSE 字节流读出 delta、工具进度、引用帧和 done 用量', async () => {
    const encoder = new TextEncoder();
    const stream = new ReadableStream<Uint8Array>({
      start(controller) {
        controller.enqueue(encoder.encode('event: delta\ndata: {"text":"你"}\n\n'));
        controller.enqueue(encoder.encode('event: delta\ndata: {"text":"好"}\n\n'));
        controller.enqueue(encoder.encode('event: tool_start\ndata: {"tool":"search","tool_call_id":"1"}\n\n'));
        controller.enqueue(encoder.encode(`event: citation\ndata: ${JSON.stringify({ tool_call_id: '1', citations: [citation] })}\n\n`));
        controller.enqueue(encoder.encode(`event: done\ndata: ${JSON.stringify({ usage: { prompt_tokens: 3, completion_tokens: 4 }, citations: [citation] })}\n\n`));
        controller.close();
      },
    });
    const fetchMock = vi.fn().mockResolvedValue(new Response(stream, { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);
    const deltas: string[] = [];
    const tools: string[] = [];
    const citations: unknown[] = [];
    const usages: number[] = [];

    const result = await streamAiConversation(
      { conversation_id: '7', message: '你好' },
      {
        onDelta: (text) => deltas.push(text),
        onToolStart: (event) => tools.push(event.tool),
        onCitation: (event) => citations.push(...event.citations),
        onDone: (usage) => usages.push((usage?.prompt_tokens ?? 0) + (usage?.completion_tokens ?? 0)),
      },
    );

    expect(result).toEqual({ completed: true, sawEvents: true });
    expect(deltas.join('')).toBe('你好');
    expect(tools).toEqual(['search']);
    expect(citations).toEqual([citation]);
    expect(usages).toEqual([7]);
    expect(fetchMock).toHaveBeenCalledWith(
      '/api/admin/v1/ai/conversations/stream',
      expect.objectContaining({ method: 'POST', credentials: 'include' }),
    );
  });

  it('重试可以使用同一个幂等键', async () => {
    const fetchMock = vi.fn().mockResolvedValue(
      new Response(new ReadableStream({ start: (controller) => controller.close() }), { status: 200 }),
    );
    vi.stubGlobal('fetch', fetchMock);

    await streamAiConversation({ conversation_id: '7', message: '你好' }, {}, { idempotencyKey: 'retry-key-1' });

    expect(fetchMock).toHaveBeenCalledWith(
      '/api/admin/v1/ai/conversations/stream',
      expect.objectContaining({
        headers: expect.objectContaining({ 'Idempotency-Key': 'retry-key-1' }),
      }),
    );
  });
});

describe('SandAI 契约封装', () => {
  it('读取 Agent、按 agent_key 建会话并封装知识库接口', async () => {
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce(ok({ items: [{ key: 'lvxu.case_assistant', owner: 'lvxu', title: '律序助手', description: '', tools: [], max_tier: 'read', model: null, knowledge_scopes: ['lvxu'] }] }))
      .mockResolvedValueOnce(ok({ id: '22', agent_key: 'lvxu.case_assistant' }))
      .mockResolvedValueOnce(ok({ items: [{ id: '1', scope: 'lvxu', name: 'laws', title: '法规库', engine: 'database', status: 1 }] }))
      .mockResolvedValueOnce(ok({ hits: [citation] }));
    vi.stubGlobal('fetch', fetchMock);

    await listAiAgents();
    await createAiConversation({ provider_id: '11', agent_key: 'lvxu.case_assistant' });
    await listAiKnowledgeCollections({ scope: 'lvxu' });
    await searchAiKnowledge({ scope: 'lvxu', query: '买卖合同', limit: 5, filters: { kind: 'law' } });

    expect(fetchMock).toHaveBeenNthCalledWith(1, '/api/admin/v1/ai/agents', expect.objectContaining({ method: 'GET' }));
    expect(fetchMock).toHaveBeenNthCalledWith(
      2,
      '/api/admin/v1/ai/conversations',
      expect.objectContaining({ method: 'POST', body: JSON.stringify({ provider_id: '11', agent_key: 'lvxu.case_assistant' }) }),
    );
    expect(fetchMock).toHaveBeenNthCalledWith(3, '/api/admin/v1/ai/knowledge/collections?scope=lvxu', expect.objectContaining({ method: 'GET' }));
    expect(fetchMock).toHaveBeenNthCalledWith(
      4,
      '/api/admin/v1/ai/knowledge/search',
      expect.objectContaining({ method: 'POST', body: JSON.stringify({ scope: 'lvxu', query: '买卖合同', limit: 5, filters: { kind: 'law' } }) }),
    );
  });
});
