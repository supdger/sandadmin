import { afterEach, describe, expect, it, vi } from 'vitest';

import { parseAiStreamEvent, streamAiConversation } from './ai';

afterEach(() => {
  vi.unstubAllGlobals();
});

describe('parseAiStreamEvent', () => {
  it('解析 delta、工具进度和 done 用量', () => {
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
    expect(parseAiStreamEvent({ event: 'done', data: '{"conversation_id":"7","usage":{"prompt_tokens":3,"completion_tokens":4}}' })).toEqual({
      type: 'done',
      conversation_id: '7',
      usage: { prompt_tokens: 3, completion_tokens: 4 },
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
    expect(parseAiStreamEvent({ event: 'unknown', data: '{"text":"x"}' })).toBeNull();
  });
});

describe('streamAiConversation', () => {
  it('从 SSE 字节流读出 delta、工具进度和 done 用量', async () => {
    const encoder = new TextEncoder();
    const stream = new ReadableStream<Uint8Array>({
      start(controller) {
        controller.enqueue(encoder.encode('event: delta\ndata: {"text":"你"}\n\n'));
        controller.enqueue(encoder.encode('event: delta\ndata: {"text":"好"}\n\n'));
        controller.enqueue(encoder.encode('event: tool_start\ndata: {"tool":"search","tool_call_id":"1"}\n\n'));
        controller.enqueue(encoder.encode('event: done\ndata: {"usage":{"prompt_tokens":3,"completion_tokens":4}}\n\n'));
        controller.close();
      },
    });
    const fetchMock = vi.fn().mockResolvedValue(new Response(stream, { status: 200 }));
    vi.stubGlobal('fetch', fetchMock);
    const deltas: string[] = [];
    const tools: string[] = [];
    const usages: number[] = [];

    const result = await streamAiConversation(
      { conversation_id: '7', message: '你好' },
      {
        onDelta: (text) => deltas.push(text),
        onToolStart: (event) => tools.push(event.tool),
        onDone: (usage) => usages.push((usage?.prompt_tokens ?? 0) + (usage?.completion_tokens ?? 0)),
      },
    );

    expect(result).toEqual({ completed: true, sawEvents: true });
    expect(deltas.join('')).toBe('你好');
    expect(tools).toEqual(['search']);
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
