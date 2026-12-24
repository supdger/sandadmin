import { describe, expect, it } from 'vitest';

import { parseSseBlock, SseParser } from './sseParser';

describe('SseParser', () => {
  it('按空行拆出完整事件并保留多行 data', () => {
    const parser = new SseParser();
    const events = parser.feed('event: delta\ndata: {"text":"你' +
      '好"}\ndata: {"text":"第二行"}\n\n');

    expect(events).toHaveLength(1);
    expect(events[0].event).toBe('delta');
    expect(events[0].data).toBe('{"text":"你好"}\n{"text":"第二行"}');
  });

  it('跨网络分片时不提前输出半条事件', () => {
    const parser = new SseParser();
    expect(parser.feed('event: done\nda')).toEqual([]);
    const events = parser.feed('ta: {"usage":{"prompt_tokens":1}}\n\n');
    expect(events).toHaveLength(1);
    expect(events[0].event).toBe('done');
  });

  it('支持 CRLF、注释行和事件 id', () => {
    const event = parseSseBlock(': keep-alive\nid: abc\nevent: error\ndata: {"message":"失败"}');
    expect(event).toEqual({ id: 'abc', event: 'error', data: '{"message":"失败"}' });
  });

  it('CRLF 被网络分片切开时仍按一个换行处理', () => {
    const parser = new SseParser();
    expect(parser.feed('event: delta\r\ndata: {"text":"好"}\r')).toEqual([]);
    expect(parser.feed('\n\r\n')).toEqual([{ event: 'delta', data: '{"text":"好"}' }]);
  });

  it('end 会冲刷最后一个没有空行结尾的事件', () => {
    const parser = new SseParser();
    parser.feed('event: done\ndata: {}');
    expect(parser.end()).toEqual([{ event: 'done', data: '{}' }]);
  });
});
