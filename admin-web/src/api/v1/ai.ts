import { env } from '@/config/env';
import { adminDelete, adminGet, adminPost, adminPut, buildDevAuthorization, type AdminQuery } from '@/lib/adminClient';
import { createIdempotencyKey } from '@/lib/idempotencyKey';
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

export interface AiProviderOption {
  id: Id;
  name: string;
  driver: 'openai' | 'anthropic' | string;
  model: string;
  status: number;
}

export interface AiAgent {
  key: string;
  owner: string;
  title: string;
  description: string;
  tools: string[];
  max_tier: string;
  model: string | null;
  knowledge_scopes: string[];
}

export interface AiConversation {
  id: Id;
  org_id: Id;
  actor_id: Id;
  provider_id: Id;
  agent_key: string;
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

export interface AiCitation {
  index: number;
  title: string;
  source_uri: string;
  snippet: string;
  score: number;
  collection_id: string;
  document_id: string;
  chunk_id: string;
  engine: string;
}

export interface AiKnowledgeCollection {
  id: Id;
  scope: string;
  name: string;
  title: string;
  engine: string;
  status: number;
}

export type AiKnowledgeFilters = Record<string, string | number | boolean>;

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
  citations?: AiCitation[];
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
  | { type: 'citation'; tool_call_id: string; citations: AiCitation[] }
  | { type: 'a2ui'; payload: unknown }
  | { type: 'error'; message: string; kind?: string; status?: number }
  | { type: 'done'; conversation_id?: string; agent_key?: string; usage?: AiUsage; citations?: AiCitation[] };

export interface AiStreamHandlers {
  onDelta?: (text: string) => void;
  onToolStart?: (event: AiToolStartEvent) => void;
  onToolResult?: (event: AiToolResultEvent) => void;
  onCitation?: (event: Extract<AiStreamEvent, { type: 'citation' }>) => void;
  onA2ui?: (payload: unknown) => void;
  onError?: (message: string, event?: Extract<AiStreamEvent, { type: 'error' }>) => void;
  onDone?: (usage: AiUsage | undefined, event: Extract<AiStreamEvent, { type: 'done' }>) => void;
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

function asCitation(value: unknown): AiCitation | null {
  if (!isRecord(value)) {
    return null;
  }
  const index = asNumber(value.index);
  const title = asString(value.title);
  const sourceUri = asString(value.source_uri);
  const snippet = asString(value.snippet);
  const score = asNumber(value.score);
  if (index === null || title === null || sourceUri === null || snippet === null || score === null) {
    return null;
  }
  return {
    index,
    title,
    source_uri: sourceUri,
    snippet,
    score,
    collection_id: asString(value.collection_id) ?? '',
    document_id: asString(value.document_id) ?? '',
    chunk_id: asString(value.chunk_id) ?? '',
    engine: asString(value.engine) ?? '',
  };
}

function asCitations(value: unknown): AiCitation[] {
  if (!Array.isArray(value)) {
    return [];
  }
  return value.map(asCitation).filter((item): item is AiCitation => item !== null);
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
  if (frame.event === 'citation') {
    const citations = asCitations(payload.citations);
    const toolCallId = asString(payload.tool_call_id);
    return citations.length === 0 || toolCallId === null
      ? null
      : { type: 'citation', tool_call_id: toolCallId, citations };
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
      ...(asString(payload.agent_key) ? { agent_key: asString(payload.agent_key)! } : {}),
      ...(usage ? { usage } : {}),
      ...(Array.isArray(payload.citations) ? { citations: asCitations(payload.citations) } : {}),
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
  options?: { idempotencyKey?: string },
): Promise<AiStreamResult> {
  const headers: Record<string, string> = {
    Accept: 'text/event-stream',
    'Content-Type': 'application/json',
    'Idempotency-Key': options?.idempotencyKey ?? createIdempotencyKey(),
  };
  headers[env.csrfHeaderName] = env.csrfHeaderValue;
  Object.assign(headers, buildDevAuthorization());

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
    if (event.type === 'citation') handlers.onCitation?.(event);
    if (event.type === 'a2ui') handlers.onA2ui?.(event.payload);
    if (event.type === 'error') handlers.onError?.(event.message, event);
    if (event.type === 'done') {
      completed = true;
      handlers.onDone?.(event.usage, event);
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

export function listAiProviderOptions(): Promise<{ items: AiProviderOption[] }> {
  return adminGet<{ items: AiProviderOption[] }>('/ai/providers/enabled');
}

export function listAiAgents(): Promise<{ items: AiAgent[] }> {
  return adminGet<{ items: AiAgent[] }>('/ai/agents');
}

export function listAiConversations(query?: AdminQuery): Promise<AiCursorPage<AiConversation>> {
  return adminGet<AiCursorPage<AiConversation>>('/ai/conversations', { query });
}

export function createAiConversation(body: { provider_id: Id; title?: string; agent_key?: string }): Promise<AiConversation> {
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

export function listAiKnowledgeCollections(query?: { scope?: string }): Promise<{ items: AiKnowledgeCollection[] }> {
  return adminGet<{ items: AiKnowledgeCollection[] }>('/ai/knowledge/collections', { query });
}

export function searchAiKnowledge(body: {
  scope: string;
  query: string;
  limit?: number;
  filters?: AiKnowledgeFilters;
}): Promise<{ hits: AiCitation[] }> {
  return adminPost<{ hits: AiCitation[] }>('/ai/knowledge/search', body);
}
