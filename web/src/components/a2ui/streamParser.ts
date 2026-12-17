import type { A2uiEnvelope } from './types';

const MESSAGE_KEYS = ['createSurface', 'updateComponents', 'updateDataModel', 'deleteSurface'] as const;

export interface A2uiStreamError {
  line: number;
  message: string;
}

type MessageHandler = (message: A2uiEnvelope) => void;
type ErrorHandler = (error: A2uiStreamError) => void;
type StreamEventHandler = (message: Record<string, unknown>) => void;

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function normalizeFrame(line: string): string | null {
  const trimmed = line.trim();
  if (!trimmed || trimmed.startsWith(':')) {
    return null;
  }
  const withoutPrefix = trimmed.startsWith('data:') ? trimmed.slice(5).trim() : trimmed;
  if (!withoutPrefix || withoutPrefix === '[DONE]') {
    return null;
  }
  return withoutPrefix;
}

function validEnvelope(value: unknown): value is A2uiEnvelope {
  if (!isObject(value)) {
    return false;
  }
  const count = MESSAGE_KEYS.filter((key) => key in value).length;
  return count === 1;
}

/**
 * A2UI v1.0 的增量 JSONL/SSE 帧解析器。传输层负责分界，这里只接受完整帧；
 * 未到换行符的尾包继续留在缓冲区，避免半截 JSON 被当成卡片执行。
 */
export class A2uiStreamParser {
  private buffer = '';
  private lineNumber = 0;

  constructor(
    private readonly onMessage: MessageHandler,
    private readonly onError?: ErrorHandler,
    private readonly onStreamEvent?: StreamEventHandler,
  ) {}

  feed(chunk: string): void {
    this.buffer += chunk;
    let index = this.buffer.indexOf('\n');
    while (index >= 0) {
      const line = this.buffer.slice(0, index);
      this.buffer = this.buffer.slice(index + 1);
      this.readLine(line);
      index = this.buffer.indexOf('\n');
    }
  }

  end(): void {
    if (this.buffer.trim()) {
      this.readLine(this.buffer);
    }
    this.buffer = '';
  }

  private readLine(line: string): void {
    this.lineNumber += 1;
    const frame = normalizeFrame(line);
    if (frame === null) {
      return;
    }
    try {
      const parsed: unknown = JSON.parse(frame);
      if (!validEnvelope(parsed)) {
        if (isObject(parsed) && typeof parsed.type === 'string' && this.onStreamEvent) {
          this.onStreamEvent(parsed);
        } else {
          this.onError?.({ line: this.lineNumber, message: '消息不是合法的 A2UI 信封' });
        }
        return;
      }
      this.onMessage(parsed);
    } catch {
      this.onError?.({ line: this.lineNumber, message: '消息不是合法 JSON' });
    }
  }
}
