import { env } from '@/config/env';
import { adminDelete, adminGet, adminPost, adminPut, type AdminQuery } from '@/lib/adminClient';
import { getToken } from '@/lib/authToken';
import { SseParser, type SseEvent } from '@/lib/sse/sseParser';
import type { JsonObject } from '@/components/a2ui/types';
import type { Id } from './types';

export interface AiProvider {
  id: Id;
  org_id: Id;
  name: string;
  driver: 'openai' | 'anthropic' | string;
  endpoint: string;
  model: string;
  has_key: boolean;
  key_last4: string;
  status: number;
  version: number;
}

export interface AiConversation {
  id: Id;
  org_id: Id;
  actor_id: Id;
  provider_id: Id;
  title: string;
  version: number;
  last_message_time: string | null;
  create_time: string | null;
  update_time: string | null;
}

export interface AiCursorPage<T> {
  items: T[];
  next_cursor: string | null;
}

export type AiMessageRole = 'system' | 'user' | 'assistant' | 'tool' | string;

export interface AiKnowledgeReference {
  id?: string;
  title: string;
  summary?: string;
  source?: string;
  url?: string;
}

export interface AiMessage {
  id: Id;
  conversation_id: Id;
  org_id: Id;
  actor_id: Id;
  role: AiMessageRole;
  content: string;
  prompt_tokens: number;
  completion_tokens: number;
  cost_micros: number;
  currency: string;
  provider: string;
  model: string;
  request_id: string;
  create_time: string | null;
  references?: AiKnowledgeReference[];
  knowledge_references?: AiKnowledgeReference[];
  sources?: AiKnowledgeReference[];
  knowledge_sources?: AiKnowledgeReference[];
  citations?: AiKnowledgeReference[];
}

export interface AiUsage {
  prompt_tokens: number;
  completion_tokens: number;
}

export interface AiToolStartEvent {
  type: 'tool_start';
  tool: string;
  tool_call_id: string;
}

export interface AiToolResultEvent {
  type: 'tool_result';
  tool: string;
  tool_call_id: string;
  state: string;
  error_code: string | null;
  output: JsonObject;
}

export type AiStreamEvent =
  | { type: 'delta'; text: string }
  | AiToolStartEvent
  | AiToolResultEvent
  | { type: 'a2ui'; payload: unknown }
  | { type: 'error'; message: string; kind?: string; status?: number }
  | { type: 'done'; conversation_id?: string; usage?: AiUsage };

export interface AiStreamHandlers {
  onDelta?: (text: string) => void;
  onToolStart?: (event: AiToolStartEvent) => void;
  onToolResult?: (event: AiToolResultEvent) => void;
  onA2ui?: (payload: unknown) => void;
  onError?: (message: string, event?: Extract<AiStreamEvent, { type: 'error' }>) => void;
  onDone?: (usage?: AiUsage) => void;
  signal?: AbortSignal;
}

export interface AiStreamResult {
  completed: boolean;
  sawEvents: boolean;
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function asString(value: unknown): string | null {
  return typeof value === 'string' ? value : null;
}

function asNumber(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

function asObject(value: unknown): JsonObject {
  return isRecord(value) ? (value as JsonObject) : {};
}

/** 把后端 SSE 事件收敛成工作台内部事件；数据形状不对时返回 null 并忽略。 */
export function parseAiStreamEvent(frame: SseEvent): AiStreamEvent | null {
  let payload: unknown;
  try {
    payload = JSON.parse(frame.data);
  } catch {
    return null;
  }
  if (!isRecord(payload)) {
    return null;
  }
  if (frame.event === 'delta') {
    const text = asString(payload.text);
    return text === null ? null : { type: 'delta', text };
  }
  if (frame.event === 'tool_start') {
    const tool = asString(payload.tool);
    const toolCallId = asString(payload.tool_call_id) ?? '';
    return tool === null ? null : { type: 'tool_start', tool, tool_call_id: toolCallId };
  }
  if (frame.event === 'tool_result') {
    const tool = asString(payload.tool);
    const state = asString(payload.state) ?? 'failed';
    if (tool === null) {
      return null;
    }
    return {
      type: 'tool_result',
      tool,
      tool_call_id: asString(payload.tool_call_id) ?? '',
      state,
      error_code: asString(payload.error_code),
      output: asObject(payload.output),
    };
  }
  if (frame.event === 'a2ui') {
    return { type: 'a2ui', payload };
  }
  if (frame.event === 'error') {
    return {
      type: 'error',
      message: asString(payload.message) ?? '生成失败了，请稍后再试',
      ...(asString(payload.kind) ? { kind: asString(payload.kind)! } : {}),
      ...(asNumber(payload.status) !== null ? { status: asNumber(payload.status)! } : {}),
    };
  }
  if (frame.event === 'done') {
    const usage = isRecord(payload.usage)
      ? {
          prompt_tokens: asNumber(payload.usage.prompt_tokens) ?? 0,
          completion_tokens: asNumber(payload.usage.completion_tokens) ?? 0,
        }
      : undefined;
    return {
      type: 'done',
      ...(asString(payload.conversation_id) ? { conversation_id: asString(payload.conversation_id)! } : {}),
      ...(usage ? { usage } : {}),
    };
  }
  return null;
}

function adminV1Url(path: string): string {
  return `${env.apiBaseUrl.replace(/\/+$/, '')}/admin/v1${path.startsWith('/') ? path : `/${path}`}`;
}

async function streamErrorMessage(response: Response): Promise<string> {
  try {
    const payload: unknown = await response.json();
    if (isRecord(payload) && typeof payload.message === 'string' && payload.message) {
      return payload.message;
    }
  } catch {
    // 非 JSON 错误体走统一兜底。
  }
  return '连不上对话服务，请稍后再试';
}

/**
 * POST /ai/conversations/stream 并逐帧读取 SSE。
 * fetch 的 AbortSignal 同时断开 HTTP 连接，后端连接关闭监听会停止上游生成。
 */
export async function streamAiConversation(
  input: { conversation_id: Id; message: string; action_context?: JsonObject },
  handlers: AiStreamHandlers,
): Promise<AiStreamResult> {
  const headers: Record<string, string> = {
    Accept: 'text/event-stream',
    'Content-Type': 'application/json',
    'Idempotency-Key': crypto.randomUUID(),
  };
  headers[env.csrfHeaderName] = env.csrfHeaderValue;
  if (import.meta.env.DEV) {
    const token = getToken();
    if (token) {
      headers.Authorization = `Bearer ${token}`;
    }
  }

  let response: Response;
  try {
    response = await fetch(adminV1Url('/ai/conversations/stream'), {
      method: 'POST',
      headers,
      credentials: 'include',
      body: JSON.stringify(input),
      signal: handlers.signal,
    });
  } catch (error) {
    if (handlers.signal?.aborted) {
      return { completed: false, sawEvents: false };
    }
    throw error;
  }
  if (!response.ok || !response.body) {
    handlers.onError?.(await streamErrorMessage(response));
    return { completed: false, sawEvents: false };
  }

  const parser = new SseParser();
  const reader = response.body.getReader();
  const decoder = new TextDecoder();
  let completed = false;
  let sawEvents = false;
  const dispatch = (frame: SseEvent) => {
    const event = parseAiStreamEvent(frame);
    if (!event) {
      return;
    }
    sawEvents = true;
    if (event.type === 'delta') handlers.onDelta?.(event.text);
    if (event.type === 'tool_start') handlers.onToolStart?.(event);
    if (event.type === 'tool_result') handlers.onToolResult?.(event);
    if (event.type === 'a2ui') handlers.onA2ui?.(event.payload);
    if (event.type === 'error') handlers.onError?.(event.message, event);
    if (event.type === 'done') {
      completed = true;
      handlers.onDone?.(event.usage);
    }
  };

  try {
    for (;;) {
      const { done, value } = await reader.read();
      if (done) {
        break;
      }
      for (const frame of parser.feed(decoder.decode(value, { stream: true }))) {
        dispatch(frame);
      }
    }
    for (const frame of parser.feed(decoder.decode())) {
      dispatch(frame);
    }
    for (const frame of parser.end()) {
      dispatch(frame);
    }
  } catch (error) {
    if (handlers.signal?.aborted) {
      return { completed: false, sawEvents };
    }
    throw error;
  }
  return { completed, sawEvents };
}

export function listAiProviders(): Promise<AiProvider[]> {
  return adminGet<AiProvider[]>('/ai/providers');
}

export function listAiConversations(query?: AdminQuery): Promise<AiCursorPage<AiConversation>> {
  return adminGet<AiCursorPage<AiConversation>>('/ai/conversations', { query });
}

export function createAiConversation(body: { provider_id: Id; title?: string }): Promise<AiConversation> {
  return adminPost<AiConversation>('/ai/conversations', body);
}

export function renameAiConversation(
  conversationId: Id,
  body: { title: string; version: number },
): Promise<Record<string, never>> {
  return adminPut<Record<string, never>>(`/ai/conversations/${encodeURIComponent(conversationId)}`, body);
}

export function deleteAiConversation(conversationId: Id): Promise<Record<string, never>> {
  return adminDelete<Record<string, never>>(`/ai/conversations/${encodeURIComponent(conversationId)}`);
}

export function listAiMessages(conversationId: Id, query?: AdminQuery): Promise<AiCursorPage<AiMessage>> {
  return adminGet<AiCursorPage<AiMessage>>(`/ai/conversations/${encodeURIComponent(conversationId)}/messages`, { query });
}
