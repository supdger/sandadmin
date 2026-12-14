import { useEffect, useMemo, useRef, useState } from 'react';

import {
  Button,
  Card,
  Collapse,
  Empty,
  Pagination,
  Tag,
  TextArea,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { IconPlus, IconSend, IconDelete, IconStop } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { sandAiApi, streamSandAiMessage, type SandAiMessage, type AiToolCall } from '@/api/v1/ai';
import { A2uiRenderer } from '@/components/a2ui/A2uiRenderer';
import { applyA2uiMessage, updateSurfaceModel, type A2uiSurfaceMap } from '@/components/a2ui/surface';
import type { A2uiActionEvent, JsonValue } from '@/components/a2ui/types';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { formatDateTime } from '@/lib/format';

function toolColor(state: AiToolCall['state']): 'green' | 'blue' | 'red' | 'orange' {
  if (state === 'succeeded') return 'green';
  if (state === 'running') return 'blue';
  if (state === 'failed') return 'red';
  return 'orange';
}

const EMPTY_SURFACE_MAP: A2uiSurfaceMap = {};
const CONVERSATION_PAGE_SIZE = 20;

function mergeTool(calls: AiToolCall[], next: AiToolCall): AiToolCall[] {
  const index = calls.findIndex((item) => item.id === next.id);
  if (index < 0) {
    return [...calls, next];
  }
  const copy = [...calls];
  copy[index] = next;
  return copy;
}

/** SandAI 内置工作台：会话列表、流式回复、工具调用折叠、上下文清理和 A2UI 卡片。 */
export function SandAiStudioPage() {
  const { t } = useTranslation('ai');
  const queryClient = useQueryClient();
  const [chosenId, setChosenId] = useState<string | null>(null);
  const [conversationPage, setConversationPage] = useState(1);
  const [input, setInput] = useState('');
  const [draft, setDraft] = useState('');
  const [toolCalls, setToolCalls] = useState<AiToolCall[]>([]);
  const [surfaceStore, setSurfaceStore] = useState<Record<string, A2uiSurfaceMap>>({});
  const [sending, setSending] = useState(false);
  const [streamStopped, setStreamStopped] = useState(false);
  const streamAbort = useRef<AbortController | null>(null);
  const messagesEndRef = useRef<HTMLDivElement | null>(null);
  const canClear = useCan('ai:studio:clear');

  const conversations = useQuery({
    queryKey: ['sand-ai', 'conversations', conversationPage],
    queryFn: () => sandAiApi.listConversations({ page: conversationPage, page_size: CONVERSATION_PAGE_SIZE }),
  });

  const selectedId = chosenId ?? (conversationPage === 1 ? (conversations.data?.items[0]?.id ?? null) : null);
  const surfaces = selectedId ? (surfaceStore[selectedId] ?? EMPTY_SURFACE_MAP) : EMPTY_SURFACE_MAP;

  const messages = useQuery({
    queryKey: ['sand-ai', 'messages', selectedId],
    queryFn: () => sandAiApi.listMessages(selectedId ?? ''),
    enabled: selectedId !== null,
  });

  const resetConversationView = () => {
    setDraft('');
    setToolCalls([]);
    setStreamStopped(false);
    streamAbort.current?.abort();
    setSending(false);
  };

  const selectConversation = (conversationId: string) => {
    resetConversationView();
    setChosenId(conversationId);
  };

  const createConversation = useMutation({
    mutationFn: () => sandAiApi.createConversation({}),
    onSuccess: (conversation) => {
      setConversationPage(1);
      selectConversation(conversation.id);
      void queryClient.invalidateQueries({ queryKey: ['sand-ai', 'conversations'] });
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('createFailed'))),
  });

  const clearContext = useMutation({
    mutationFn: (conversationId: string) => sandAiApi.clearContext(conversationId),
    onSuccess: () => {
      Toast.success(t('clearSuccess'));
      setSurfaceStore((current) => {
        if (!selectedId || !(selectedId in current)) {
          return current;
        }
        const next = { ...current };
        delete next[selectedId];
        return next;
      });
      void queryClient.invalidateQueries({ queryKey: ['sand-ai', 'messages', selectedId] });
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('clearFailed'))),
  });

  const refreshMessages = () => {
    void queryClient.invalidateQueries({ queryKey: ['sand-ai', 'messages', selectedId] });
    void queryClient.invalidateQueries({ queryKey: ['sand-ai', 'conversations'] });
  };

  const send = async () => {
    const conversationId = selectedId;
    const content = input.trim();
    if (!conversationId || !content || sending) {
      return;
    }
    const controller = new AbortController();
    streamAbort.current = controller;
    setSending(true);
    setInput('');
    setDraft('');
    setToolCalls([]);
    setStreamStopped(false);
    let failed = false;
    try {
      await streamSandAiMessage(conversationId, content, {
        signal: controller.signal,
        onDelta: (text) => setDraft((current) => current + text),
        onA2ui: (message) =>
          setSurfaceStore((current) => ({
            ...current,
            [conversationId]: applyA2uiMessage(current[conversationId] ?? {}, message),
          })),
        onToolCall: (toolCall) => setToolCalls((current) => mergeTool(current, toolCall)),
        onDone: () => {
          setDraft('');
          refreshMessages();
        },
        onError: (message) => {
          failed = true;
          Toast.error(message || t('sendFailed'));
        },
      });
      if (failed) {
        setInput(content);
      }
    } catch (error) {
      if (!controller.signal.aborted) {
        setInput(content);
        Toast.error(adminErrorMessage(error, t('sendFailed')));
      }
    } finally {
      if (controller.signal.aborted) {
        setStreamStopped(true);
      }
      setSending(false);
    }
  };

  const stopStreaming = () => {
    streamAbort.current?.abort();
  };

  const actionMutation = useMutation({
    mutationFn: (event: A2uiActionEvent & { conversationId: string }) =>
      sandAiApi.sendAction(event.conversationId, {
        name: event.name,
        user_message: event.userMessage,
        context: { ...event.context, surface_id: event.surfaceId },
      }),
    onSuccess: () => Toast.success(t('actionAccepted')),
    onError: (error) => Toast.error(adminErrorMessage(error, t('actionFailed'))),
  });

  const handleCardAction = (event: A2uiActionEvent) => {
    if (!selectedId) {
      return;
    }
    actionMutation.mutate({ ...event, conversationId: selectedId });
  };

  const handleDataChange = (surfaceId: string, path: string, value: JsonValue) => {
    if (!selectedId) {
      return;
    }
    setSurfaceStore((current) => ({
      ...current,
      [selectedId]: updateSurfaceModel(current[selectedId] ?? {}, surfaceId, path, value),
    }));
  };

  const messageItems = messages.data?.items;
  const items = useMemo(() => messageItems ?? [], [messageItems]);
  const orderedSurfaces = useMemo(() => {
    const linked = new Set(items.map((message) => message.a2ui_surface_id).filter((id): id is string => typeof id === 'string'));
    return Object.values(surfaces).filter((surface) => !linked.has(surface.surfaceId));
  }, [items, surfaces]);

  useEffect(() => {
    if (typeof messagesEndRef.current?.scrollIntoView === 'function') {
      messagesEndRef.current.scrollIntoView({ block: 'end' });
    }
  }, [items.length, draft, toolCalls.length, orderedSurfaces.length, selectedId]);

  const renderToolCalls = (calls: AiToolCall[]) => {
    if (calls.length === 0) {
      return null;
    }
    return (
      <Collapse>
        <Collapse.Panel itemKey="tools" header={t('toolCalls', { count: calls.length })}>
          <div className="flex flex-col gap-2">
            {calls.map((call) => (
              <div key={call.id} className="rounded border border-[var(--semi-color-border)] p-2">
                <div className="mb-1 flex items-center gap-2">
                  <Typography.Text strong>{call.name}</Typography.Text>
                  <Tag color={toolColor(call.state)}>{t(`toolStates.${call.state}`)}</Tag>
                </div>
                <Typography.Text size="small">{call.summary}</Typography.Text>
                {call.detail ? (
                  <Typography.Text type="tertiary" size="small" ellipsis={{ rows: 2, showTooltip: true }}>
                    {call.detail}
                  </Typography.Text>
                ) : null}
              </div>
            ))}
          </div>
        </Collapse.Panel>
      </Collapse>
    );
  };

  const renderMessage = (message: SandAiMessage) => (
    <div key={message.id} className={`flex ${message.role === 'user' ? 'justify-end' : 'justify-start'}`}>
      <div className={`max-w-[80%] rounded-lg p-3 ${message.role === 'user' ? 'bg-[var(--semi-color-primary-light-default)]' : 'bg-[var(--semi-color-fill-0)]'}`}>
        <div className="mb-1 flex items-center gap-2">
          <Typography.Text strong size="small">{t(`roles.${message.role}`)}</Typography.Text>
          <Typography.Text type="tertiary" size="small">{formatDateTime(message.create_time)}</Typography.Text>
        </div>
        <Typography.Text style={{ whiteSpace: 'pre-wrap' }}>{message.content}</Typography.Text>
        {renderToolCalls(message.tool_calls)}
        {message.a2ui_surface_id && surfaces[message.a2ui_surface_id] ? (
          <div className="mt-3">
            <A2uiRenderer
              surface={surfaces[message.a2ui_surface_id]}
              onAction={handleCardAction}
              onDataModelChange={handleDataChange}
            />
          </div>
        ) : null}
      </div>
    </div>
  );

  return (
    <div className="flex h-full flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <div className="flex gap-2">
            <Button icon={<IconPlus />} loading={createConversation.isPending} onClick={() => createConversation.mutate()}>
              {t('newConversation')}
            </Button>
            <Button
              icon={<IconDelete />}
              type="warning"
              disabled={!selectedId || !canClear}
              onClick={() => {
                if (!selectedId) return;
                confirmDanger({
                  title: t('clearConfirmTitle'),
                  content: t('clearConfirmContent'),
                  okText: t('clearContext'),
                  cancelText: t('cancel'),
                  onOk: () => clearContext.mutate(selectedId),
                });
              }}
            >
              {t('clearContext')}
            </Button>
          </div>
        }
      />

      <div className="grid min-h-[560px] flex-1 grid-cols-1 gap-4 lg:grid-cols-[280px_1fr]">
        <Card title={t('title')} className="overflow-hidden">
          {conversations.isError ? (
            <ErrorState kind="error" error={conversations.error} showHome={false} title={t('loadFailed')} onRetry={() => void conversations.refetch()} />
          ) : (conversations.data?.items ?? []).length === 0 ? (
            <Empty title={t('emptyConversations')} />
          ) : (
            <div className="flex flex-col gap-2">
              {(conversations.data?.items ?? []).map((conversation) => (
                <button
                  key={conversation.id}
                  type="button"
                  className={`rounded border p-3 text-left ${selectedId === conversation.id ? 'border-[var(--semi-color-primary)] bg-[var(--semi-color-primary-light-default)]' : 'border-[var(--semi-color-border)]'}`}
                  onClick={() => selectConversation(conversation.id)}
                >
                  <Typography.Text strong ellipsis={{ rows: 1, showTooltip: true }}>
                    {conversation.title || t('untitled')}
                  </Typography.Text>
                  <br />
                  <Typography.Text type="tertiary" size="small">
                    {t('messageCount', { count: conversation.message_count })} · {formatDateTime(conversation.update_time)}
                  </Typography.Text>
                </button>
              ))}
            </div>
          )}
          {(conversations.data?.total ?? 0) > CONVERSATION_PAGE_SIZE ? (
            <div className="mt-3 flex justify-center">
              <Pagination currentPage={conversationPage} pageSize={CONVERSATION_PAGE_SIZE} total={conversations.data?.total ?? 0} onPageChange={setConversationPage} />
            </div>
          ) : null}
        </Card>

        <Card className="flex min-h-[560px] flex-col">
          <div className="flex flex-1 flex-col gap-3 overflow-y-auto pb-4">
            {messages.isPending ? (
              <div className="flex flex-col gap-3">
                <div className="h-16 w-3/5 animate-pulse rounded-lg bg-[var(--semi-color-fill-1)]" />
                <div className="ml-auto h-12 w-2/5 animate-pulse rounded-lg bg-[var(--semi-color-fill-1)]" />
                <div className="h-20 w-4/5 animate-pulse rounded-lg bg-[var(--semi-color-fill-1)]" />
              </div>
            ) : items.length === 0 && !draft ? (
              <Empty title={t('emptyMessages')} />
            ) : (
              items.map(renderMessage)
            )}
            {toolCalls.length > 0 ? (
              <div className="flex justify-start">
                <div className="max-w-[80%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">{renderToolCalls(toolCalls)}</div>
              </div>
            ) : null}
            {orderedSurfaces.map((surface) => (
              <div key={surface.surfaceId} className="flex justify-start">
                <div className="max-w-[80%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                  <Typography.Text strong size="small">{t('interactiveCard')}</Typography.Text>
                  <div className="mt-2">
                    <A2uiRenderer surface={surface} onAction={handleCardAction} onDataModelChange={handleDataChange} />
                  </div>
                </div>
              </div>
            ))}
            {draft ? (
              <div className="flex justify-start">
                <div className="max-w-[80%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                  <Typography.Text strong size="small">{t('assistant')}</Typography.Text>
                  <Typography.Text style={{ whiteSpace: 'pre-wrap', display: 'block' }}>{draft}</Typography.Text>
                  <Typography.Text type="tertiary" size="small">
                    {streamStopped ? t('stopped') : t('streaming')}
                  </Typography.Text>
                </div>
              </div>
            ) : null}
            <div ref={messagesEndRef} />
          </div>

          <div className="flex items-end gap-2 border-t border-[var(--semi-color-border)] pt-3">
            <TextArea
              value={input}
              onChange={setInput}
              autosize={{ minRows: 2, maxRows: 6 }}
              placeholder={t('inputPlaceholder')}
              disabled={!selectedId || sending}
              onKeyDown={(event) => {
                if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                  event.preventDefault();
                  void send();
                }
              }}
            />
            {sending ? (
              <Button theme="light" icon={<IconStop />} onClick={stopStreaming}>
                {t('stop')}
              </Button>
            ) : null}
            <Button
              theme="solid"
              icon={<IconSend />}
              loading={sending}
              disabled={!selectedId || !input.trim() || sending}
              onClick={() => void send()}
            >
              {sending ? t('sending') : t('send')}
            </Button>
          </div>
        </Card>
      </div>
    </div>
  );
}
