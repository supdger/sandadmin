import { describe, expect, it, vi } from 'vitest';

import { A2uiStreamParser } from './streamParser';
import type { A2uiEnvelope } from './types';

describe('A2uiStreamParser', () => {
  it('parses complete JSONL messages across arbitrary chunks', () => {
    const messages: A2uiEnvelope[] = [];
    const parser = new A2uiStreamParser((message) => messages.push(message));
    const first = JSON.stringify({ createSurface: { surfaceId: 'card_1' } });
    const second = JSON.stringify({ updateDataModel: { surfaceId: 'card_1', path: '/name', value: '张三' } });
    const stream = `${first}\n${second}\n`;

    parser.feed(stream.slice(0, 17));
    expect(messages).toHaveLength(0);
    parser.feed(stream.slice(17, 43));
    expect(messages).toHaveLength(1);
    parser.feed(stream.slice(43));
    expect(messages).toHaveLength(2);
    expect(messages[1].updateDataModel?.value).toBe('张三');
  });

  it('accepts SSE data frames and ignores DONE and comments', () => {
    const onMessage = vi.fn();
    const parser = new A2uiStreamParser(onMessage);

    parser.feed(': ping\n');
    parser.feed(`data: ${JSON.stringify({ deleteSurface: { surfaceId: 'card_1' } })}\n`);
    parser.feed('data: [DONE]\n');

    expect(onMessage).toHaveBeenCalledTimes(1);
    expect(onMessage).toHaveBeenCalledWith({ deleteSurface: { surfaceId: 'card_1' } });
  });

  it('reports malformed JSON and non A2UI envelopes without throwing', () => {
    const errors: string[] = [];
    const parser = new A2uiStreamParser(
      () => undefined,
      (error) => errors.push(error.message),
    );

    parser.feed('{"createSurface":\n');
    parser.feed(`${JSON.stringify({ type: 'delta', text: 'x' })}\n`);
    parser.end();

    expect(errors).toEqual(['消息不是合法 JSON', '消息不是合法的 A2UI 信封']);
  });

  it('waits for the final partial frame until end', () => {
    const messages: A2uiEnvelope[] = [];
    const parser = new A2uiStreamParser((message) => messages.push(message));
    const frame = JSON.stringify({ updateComponents: { surfaceId: 'card_1', components: [] } });

    parser.feed(frame.slice(0, 20));
    expect(messages).toHaveLength(0);
    parser.feed(frame.slice(20));
    parser.end();

    expect(messages).toHaveLength(1);
  });
});
