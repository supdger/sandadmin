import { env } from '@/config/env';
import { adminGet, adminPost } from '@/lib/adminClient';
import { getAuthSessionEpoch, getToken, isAuthSessionEpochCurrent } from '@/lib/authToken';
import { eventBus } from '@/lib/eventBus';
import { getCurrentOrgId } from '@/lib/orgContext';
import { A2uiStreamParser } from '@/components/a2ui/streamParser';
import type { A2uiEnvelope } from '@/components/a2ui/types';
import type { Id, Page } from './types';

export interface SandAiConversation {
  id: Id;
  title: string;
  state: 'active' | 'archived';
  message_count: number;
  update_time: string;
  create_time: string;
}

export type AiMessageRole = 'user' | 'assistant' | 'tool' | 'system';

export interface AiToolCall {
  id: Id;
  name: string;
  state: 'running' | 'succeeded' | 'failed' | 'waiting_confirm';
  summary: string;
  detail: string | null;
  create_time: string;
  finish_time: string | null;
}

export interface SandAiMessage {
  id: Id;
  conversation_id: Id;
  role: AiMessageRole;
  content: string;
  a2ui_surface_id: string | null;
  tool_calls: AiToolCall[];
  create_time: string;
}

export interface AiStreamHandlers {
  onDelta?: (text: string) => void;
  onA2ui?: (message: A2uiEnvelope) => void;
  onToolCall?: (toolCall: AiToolCall) => void;
  onDone?: (message: SandAiMessage | null) => void;
  onError?: (message: string) => void;
  signal?: AbortSignal;
}

function adminV1Url(path: string): string {
  return `${env.apiBaseUrl.replace(/\/+$/, '')}/admin/v1${path.startsWith('/') ? path : `/${path}`}`;
}

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

async function errorMessageFrom(response: Response): Promise<string | null> {
  try {
    const payload: unknown = await response.json();
    if (isObject(payload) && typeof payload.message === 'string' && payload.message) {
      return payload.message;
    }
  } catch {
    // 流式错误体不可读时使用统一兜底。
  }
  return null;
}

/**
 * 发送消息并读取 JSONL 流。A2UI 信封原样交给白名单渲染器；
 * `{type:"delta"|"tool_call"|"done"|"error"}` 是对话工作台自己的流事件。
 */
export async function streamSandAiMessage(
  conversationId: Id,
  content: string,
  handlers: AiStreamHandlers,
): Promise<void> {
  const headers: Record<string, string> = {
    Accept: 'application/x-ndjson, application/json',
    'Content-Type': 'application/json',
    'Idempotency-Key': crypto.randomUUID(),
  };
  headers[env.csrfHeaderName] = env.csrfHeaderValue;
  const orgId = getCurrentOrgId();
  if (orgId !== null) {
    headers['X-Org-Id'] = orgId;
  }
  const token = getToken();
  if (token) {
    headers.Authorization = `Bearer ${token}`;
  }
  const requestEpoch = getAuthSessionEpoch();
  const response = await fetch(adminV1Url(`/ai/conversations/${encodeURIComponent(conversationId)}/messages/stream`), {
    method: 'POST',
    headers,
    credentials: 'same-origin',
    body: JSON.stringify({ content }),
    signal: handlers.signal,
  });
  if (!response.ok || !response.body) {
    const message = (await errorMessageFrom(response)) ?? '';
    if (response.status === 401 && isAuthSessionEpochCurrent(requestEpoch)) {
      eventBus.emit('session:expired', { message });
    }
    handlers.onError?.(message);
    return;
  }

  const parser = new A2uiStreamParser(
    (message: A2uiEnvelope) => handlers.onA2ui?.(message),
    () => handlers.onError?.(''),
    (parsed) => {
      if (parsed.type === 'delta' && typeof parsed.text === 'string') {
        handlers.onDelta?.(parsed.text);
      } else if (parsed.type === 'tool_call' && isObject(parsed.tool_call)) {
        handlers.onToolCall?.(parsed.tool_call as unknown as AiToolCall);
      } else if (parsed.type === 'done') {
        handlers.onDone?.(isObject(parsed.message) ? (parsed.message as unknown as SandAiMessage) : null);
      } else if (parsed.type === 'error') {
        handlers.onError?.(typeof parsed.message === 'string' ? parsed.message : '');
      }
    },
  );
  const reader = response.body.getReader();
  const decoder = new TextDecoder();

  for (;;) {
    const { done, value } = await reader.read();
    if (done) break;
    parser.feed(decoder.decode(value, { stream: true }));
  }
  parser.feed(decoder.decode());
  parser.end();
}

export const sandAiApi = {
  listConversations(query?: { page?: number; page_size?: number }) {
    return adminGet<Page<SandAiConversation>>('/ai/conversations', { query });
  },
  createConversation(data: { title?: string }) {
    return adminPost<SandAiConversation>('/ai/conversations', data);
  },
  listMessages(conversationId: Id) {
    return adminGet<{ items: SandAiMessage[] }>(`/ai/conversations/${encodeURIComponent(conversationId)}/messages`);
  },
  clearContext(conversationId: Id) {
    return adminPost<Record<string, never>>(`/ai/conversations/${encodeURIComponent(conversationId)}/context/clear`, {});
  },
  sendAction(conversationId: Id, data: { name: string; user_message?: string; context?: Record<string, unknown> }) {
    return adminPost<Record<string, never>>(`/ai/conversations/${encodeURIComponent(conversationId)}/actions`, data);
  },
};
