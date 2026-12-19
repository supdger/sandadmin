export interface SseEvent {
  event: string;
  data: string;
  id?: string;
}

function isLineBreak(char: string | undefined): boolean {
  return char === '\n' || char === '\r';
}

function findEventEnd(buffer: string): { index: number; end: number } | null {
  for (let index = 0; index < buffer.length; index += 1) {
    if (!isLineBreak(buffer[index])) {
      continue;
    }
    if (buffer[index] === '\r' && index + 1 >= buffer.length) {
      return null;
    }
    const firstLength = buffer[index] === '\r' && buffer[index + 1] === '\n' ? 2 : 1;
    const secondIndex = index + firstLength;
    if (!isLineBreak(buffer[secondIndex])) {
      index = secondIndex - 1;
      continue;
    }
    if (buffer[secondIndex] === '\r' && secondIndex + 1 < buffer.length && buffer[secondIndex + 1] === '\n') {
      return { index, end: secondIndex + 2 };
    }
    return { index, end: secondIndex + 1 };
  }
  return null;
}

/** 增量 SSE 解析器：只输出完整事件块，支持多行 data 与 CRLF。 */
export class SseParser {
  private buffer = '';

  feed(chunk: string): SseEvent[] {
    this.buffer += chunk;
    const events: SseEvent[] = [];
    for (;;) {
      const end = findEventEnd(this.buffer);
      if (!end) {
        break;
      }
      const block = this.buffer.slice(0, end.index);
      this.buffer = this.buffer.slice(end.end);
      const event = parseSseBlock(block);
      if (event) {
        events.push(event);
      }
    }
    return events;
  }

  end(): SseEvent[] {
    const rest = this.buffer;
    this.buffer = '';
    if (!rest) {
      return [];
    }
    const event = parseSseBlock(rest);
    return event ? [event] : [];
  }
}

export function parseSseBlock(block: string): SseEvent | null {
  let event = 'message';
  let id: string | undefined;
  const payloadLines: string[] = [];
  for (const line of block.replace(/\r\n/g, '\n').replace(/\r/g, '\n').split('\n')) {
    if (!line || line.startsWith(':')) {
      continue;
    }
    const colon = line.indexOf(':');
    const field = colon >= 0 ? line.slice(0, colon) : line;
    let value = colon >= 0 ? line.slice(colon + 1) : '';
    if (value.startsWith(' ')) {
      value = value.slice(1);
    }
    if (field === 'event') {
      event = value;
    } else if (field === 'data') {
      payloadLines.push(value);
    } else if (field === 'id') {
      id = value;
    }
  }
  if (payloadLines.length === 0) {
    return null;
  }
  return { event, data: payloadLines.join('\n'), ...(id === undefined ? {} : { id }) };
}
