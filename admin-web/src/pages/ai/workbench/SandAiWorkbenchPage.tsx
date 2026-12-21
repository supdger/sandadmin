import { useEffect, useMemo, useRef, useState } from 'react';

import { IconSend, IconStop } from '@douyinfe/semi-icons';
import { Button, Card, Select, TextArea, Toast, Typography } from '@douyinfe/semi-ui';
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  createAiConversation,
  deleteAiConversation,
  listAiAgents,
  listAiConversations,
  listAiMessages,
  listAiProviderOptions,
  renameAiConversation,
  streamAiConversation,
  type AiCitation,
  type AiConversation,
  type AiMessage,
  type AiToolResultEvent,
  type AiToolStartEvent,
} from '@/api/v1/ai';
import { AiProviderOnboarding } from '@/components/ai/AiProviderOnboarding';
import { A2uiRenderer } from '@/components/a2ui/A2uiRenderer';
import { applyA2uiMessage } from '@/components/a2ui/surface';
import type { A2uiActionDispatch, A2uiSurfaceMap, JsonObject } from '@/components/a2ui/types';
import { validateA2uiEnvelope } from '@/components/a2ui/validate';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { renderMarkdown } from '@/lib/markdown';
import { CitationList } from './CitationList';
import { ConversationSidebar } from './ConversationSidebar';
import { MessageBubble } from './MessageBubble';
import { RenameConversationModal } from './RenameConversationModal';
import { ToolCallList, type ToolCallProgress } from './ToolCallList';

const PAGE_SIZE = 20;
const EMPTY_SURFACE_MAP: A2uiSurfaceMap = {};
const CONVERSATION_STORAGE_KEY = 'sandai.workbench.conversationId';

function readStoredConversationId(): string | null {
  try {
    const value = window.localStorage.getItem(CONVERSATION_STORAGE_KEY);
    return value && /^[1-9][0-9]{0,18}$/.test(value) ? value : null;
  } catch {
    return null;
  }
}

function writeStoredConversationId(conversationId: string | null): void {
  try {
    if (conversationId === null) {
      window.localStorage.removeItem(CONVERSATION_STORAGE_KEY);
    } else {
      window.localStorage.setItem(CONVERSATION_STORAGE_KEY, conversationId);
    }
  } catch {
    // 无痕模式禁用本地存储时，仅失去刷新保留会话这个增强体验。
  }
}

interface RetryTurn {
  content: string;
  actionContext?: JsonObject;
  idempotencyKey: string;
}

function mergeToolStart(current: ToolCallProgress[], event: AiToolStartEvent): ToolCallProgress[] {
  const key = event.tool_call_id || `${event.tool}-${current.length}`;
  if (current.some((call) => call.key === key)) {
    return current;
  }
  return [...current, { key, tool: event.tool, state: 'running', error_code: null }];
}

function mergeToolResult(current: ToolCallProgress[], event: AiToolResultEvent): ToolCallProgress[] {
  const key = event.tool_call_id || `${event.tool}-result`;
  const index = current.findIndex((call) => call.key === key || (call.tool === event.tool && call.state === 'running'));
  const next: ToolCallProgress = {
    key,
    tool: event.tool,
    state: event.state,
    error_code: event.error_code,
    output: event.output,
  };
  if (index < 0) {
    return [...current, next];
  }
  return current.map((call, itemIndex) => (itemIndex === index ? next : call));
}

function orderedMessages(pages: { items: AiMessage[] }[] | undefined): AiMessage[] {
  const seen = new Set<string>();
  const items: AiMessage[] = [];
  for (const message of (pages ?? []).flatMap((page) => page.items).reverse()) {
    if (!seen.has(message.id)) {
      seen.add(message.id);
      items.push(message);
    }
  }
  return items;
}

function mergeCitations(current: AiCitation[], fresh: AiCitation[]): AiCitation[] {
  const seen = new Set(current.map((item) => `${item.index}:${item.document_id}:${item.chunk_id}`));
  const additions = fresh.filter((item) => {
    const key = `${item.index}:${item.document_id}:${item.chunk_id}`;
    if (seen.has(key)) {
      return false;
    }
    seen.add(key);
    return true;
  });
  return [...current, ...additions];
}

export function SandAiWorkbenchPage() {
  const { t } = useTranslation('ai');
  const queryClient = useQueryClient();
  const canCreateConversation = useCan('ai:conversation:create');
  const canRenameConversation = useCan('ai:conversation:update');
  const canDeleteConversation = useCan('ai:conversation:delete');
  const canChat = useCan('ai:conversation:chat');
  const [chosenConversationId, setSelectedId] = useState<string | null>(() => readStoredConversationId());
  const [chosenProviderId, setSelectedProviderId] = useState<string | null>(null);
  const [chosenAgentKey, setChosenAgentKey] = useState<string | null>(null);
  const [input, setInput] = useState('');
  const [draft, setDraft] = useState('');
  const [pendingUserMessage, setPendingUserMessage] = useState<string | null>(null);
  const [toolCalls, setToolCalls] = useState<ToolCallProgress[]>([]);
  const [surfaceStore, setSurfaceStore] = useState<Record<string, A2uiSurfaceMap>>({});
  const [sending, setSending] = useState(false);
  const [streamNotice, setStreamNotice] = useState<string | null>(null);
  const [streamUsage, setStreamUsage] = useState<{ prompt_tokens: number; completion_tokens: number } | null>(null);
  const [streamCitations, setStreamCitations] = useState<AiCitation[]>([]);
  const [retryTurn, setRetryTurn] = useState<RetryTurn | null>(null);
  const [cardWarning, setCardWarning] = useState(false);
  const [renameTarget, setRenameTarget] = useState<AiConversation | null>(null);
  const streamAbort = useRef<AbortController | null>(null);
  const streamSequence = useRef(0);
  const bottomRef = useRef<HTMLDivElement | null>(null);

  const providersQuery = useQuery({
    queryKey: ['ai', 'provider-options'],
    queryFn: listAiProviderOptions,
    retry: 1,
  });
  const enabledProviders = useMemo(() => providersQuery.data?.items ?? [], [providersQuery.data]);

  const agentsQuery = useQuery({
    queryKey: ['ai', 'agents'],
    queryFn: listAiAgents,
    retry: 1,
  });
  const agents = useMemo(() => agentsQuery.data?.items ?? [], [agentsQuery.data]);

  const selectedProviderId = chosenProviderId ?? enabledProviders[0]?.id ?? null;
  const selectedAgentKey =
    chosenAgentKey ?? agents.find((agent) => agent.key === 'sandadmin.assistant')?.key ?? agents[0]?.key ?? null;

  const conversationsQuery = useInfiniteQuery({
    queryKey: ['ai', 'conversations'],
    queryFn: ({ pageParam }) => listAiConversations({ cursor: pageParam, limit: PAGE_SIZE }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (lastPage) => lastPage.next_cursor ?? undefined,
  });
  const conversations = useMemo(
    () => (conversationsQuery.data?.pages ?? []).flatMap((page) => page.items),
    [conversationsQuery.data],
  );

  const selectedId = chosenConversationId ?? conversations[0]?.id ?? null;

  const messagesQuery = useInfiniteQuery({
    queryKey: ['ai', 'messages', selectedId],
    queryFn: ({ pageParam }) => listAiMessages(selectedId ?? '', { cursor: pageParam, limit: PAGE_SIZE }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (lastPage) => lastPage.next_cursor ?? undefined,
    enabled: selectedId !== null,
  });
  const messages = useMemo(() => orderedMessages(messagesQuery.data?.pages), [messagesQuery.data]);
  const surfaces = selectedId ? (surfaceStore[selectedId] ?? EMPTY_SURFACE_MAP) : EMPTY_SURFACE_MAP;
  const orderedSurfaces = Object.values(surfaces);
  const draftHtml = useMemo(() => renderMarkdown(draft), [draft]);

  const resetLiveConversation = () => {
    streamSequence.current += 1;
    streamAbort.current?.abort();
    streamAbort.current = null;
    setSending(false);
    setDraft('');
    setPendingUserMessage(null);
    setToolCalls([]);
    setStreamNotice(null);
    setStreamUsage(null);
    setStreamCitations([]);
    setRetryTurn(null);
    setCardWarning(false);
  };

  const selectConversation = (conversation: AiConversation) => {
    resetLiveConversation();
    setSelectedId(conversation.id);
  };

  const refreshConversations = () => queryClient.invalidateQueries({ queryKey: ['ai', 'conversations'] });

  const createMutation = useMutation({
    mutationFn: () => {
      if (!selectedProviderId) {
        throw new Error('provider missing');
      }
      return createAiConversation({
        provider_id: selectedProviderId,
        ...(selectedAgentKey ? { agent_key: selectedAgentKey } : {}),
      });
    },
    onSuccess: (conversation) => {
      resetLiveConversation();
      setSelectedId(conversation.id);
      void refreshConversations();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('createFailed'))),
  });

  const renameMutation = useMutation({
    mutationFn: (inputRename: { conversation: AiConversation; title: string }) =>
      renameAiConversation(inputRename.conversation.id, {
        title: inputRename.title,
        version: inputRename.conversation.version,
      }),
    onSuccess: () => {
      setRenameTarget(null);
      void refreshConversations();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('renameFailed'))),
  });

  const deleteMutation = useMutation({
    mutationFn: (conversation: AiConversation) => deleteAiConversation(conversation.id),
    onSuccess: (_data, conversation) => {
      if (conversation.id === selectedId) {
        resetLiveConversation();
        setSelectedId(null);
      }
      void refreshConversations();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('deleteFailed'))),
  });

  const confirmDelete = (conversation: AiConversation) => {
    confirmDanger({
      title: t('deleteTitle'),
      content: t('deleteContent'),
      okText: t('deleteOk'),
      cancelText: t('deleteCancel'),
      onOk: () => deleteMutation.mutateAsync(conversation).then(() => undefined),
    });
  };

  const startStream = async (content: string, actionContext?: JsonObject, idempotencyKey: string = crypto.randomUUID()) => {
    const conversationId = selectedId;
    const message = content.trim();
    if (!conversationId || !message || sending || !canChat) {
      return;
    }
    const controller = new AbortController();
    const sequence = streamSequence.current + 1;
    streamSequence.current = sequence;
    streamAbort.current = controller;
    const alive = () => streamSequence.current === sequence && !controller.signal.aborted;
    setSending(true);
    if (!actionContext) {
      setInput('');
    }
    setDraft('');
    setPendingUserMessage(message);
    setToolCalls([]);
    setStreamNotice(null);
    setStreamUsage(null);
    setStreamCitations([]);
    setRetryTurn(null);
    setCardWarning(false);
    let streamCompleted = false;
    const retry: RetryTurn = {
      content: message,
      ...(actionContext ? { actionContext } : {}),
      idempotencyKey,
    };
    try {
      const result = await streamAiConversation(
        {
          conversation_id: conversationId,
          message,
          ...(actionContext ? { action_context: actionContext } : {}),
        },
        {
          signal: controller.signal,
          onDelta: (text) => {
            if (alive()) setDraft((current) => current + text);
          },
          onToolStart: (event) => {
            if (alive()) setToolCalls((current) => mergeToolStart(current, event));
          },
          onToolResult: (event) => {
            if (alive()) setToolCalls((current) => mergeToolResult(current, event));
          },
          onCitation: (event) => {
            if (alive()) setStreamCitations((current) => mergeCitations(current, event.citations));
          },
          onA2ui: (payload) => {
            if (!alive()) return;
            const validation = validateA2uiEnvelope(payload);
            if (!validation.ok) {
              setCardWarning(true);
              return;
            }
            setSurfaceStore((current) => ({
              ...current,
              [conversationId]: applyA2uiMessage(current[conversationId] ?? {}, validation.envelope),
            }));
          },
          onError: (messageText) => {
            if (alive()) {
              setStreamNotice(messageText || t('streamError'));
            }
          },
          onDone: (usage, event) => {
            if (alive()) {
              setStreamUsage(usage ?? null);
              if (event.citations) {
                setStreamCitations((current) => mergeCitations(current, event.citations ?? []));
              }
              setRetryTurn(null);
              setDraft('');
            }
          },
        },
        { idempotencyKey },
      );
      streamCompleted = result.completed;
      if (alive() && !result.completed) {
        setStreamNotice((current) => current ?? t('disconnected'));
        setRetryTurn(retry);
      }
    } catch (error) {
      if (alive()) {
        setStreamNotice(error instanceof TypeError ? t('networkError') : adminErrorMessage(error, t('sendFailed')));
        setRetryTurn(retry);
      }
    } finally {
      if (streamSequence.current === sequence) {
        setSending(false);
        streamAbort.current = null;
        setPendingUserMessage(null);
        await Promise.allSettled([
          queryClient.invalidateQueries({ queryKey: ['ai', 'messages', conversationId] }),
          queryClient.invalidateQueries({ queryKey: ['ai', 'conversations'] }),
        ]);
        if (streamSequence.current === sequence) {
          setStreamUsage(null);
          if (streamCompleted) {
            setStreamCitations([]);
          }
        }
      }
    }
  };

  const stopStream = () => {
    streamAbort.current?.abort();
    setSending(false);
    setStreamNotice(t('stopped'));
    setStreamCitations([]);
    setDraft('');
    setPendingUserMessage(null);
  };

  const handleCardAction = (event: A2uiActionDispatch) => {
    const context: JsonObject = {
      name: event.name,
      surface_id: event.surfaceId,
      ...(event.context ? { context: event.context } : {}),
    };
    Toast.info(t('actionSent'));
    void startStream(event.userMessage?.trim() || t('actionFallback'), context);
  };

  useEffect(() => {
    if (typeof bottomRef.current?.scrollIntoView === 'function') {
      bottomRef.current.scrollIntoView({ block: 'end' });
    }
  }, [messages.length, draft, toolCalls.length, orderedSurfaces.length, pendingUserMessage, streamCitations.length]);

  useEffect(
    () => () => {
      streamSequence.current += 1;
      streamAbort.current?.abort();
    },
    [],
  );

  useEffect(() => {
    writeStoredConversationId(selectedId);
  }, [selectedId]);

  const providerOptions = enabledProviders.map((provider) => ({
    value: provider.id,
    label: `${provider.name} · ${provider.model}`,
  }));
  const agentOptions = agents.map((agent) => ({
    value: agent.key,
    label: agent.owner === 'sandadmin' ? agent.title : `${agent.title} · ${agent.owner}`,
  }));

  const canUseWorkbench = !conversationsQuery.isError;
  const showProviderOnboarding = providersQuery.isSuccess && enabledProviders.length === 0;

  return (
    <div className="flex h-full flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <div className="flex min-w-[280px] flex-col gap-3 md:min-w-[560px] md:flex-row">
            <div className="flex min-w-[260px] flex-1 flex-col gap-1">
              <Typography.Text size="small" type="secondary">{t('providerLabel')}</Typography.Text>
              <Select
                value={selectedProviderId ?? undefined}
                optionList={providerOptions}
                placeholder={t('providerEmpty')}
                disabled={enabledProviders.length === 0 || sending}
                onChange={(value) => setSelectedProviderId(String(value))}
              />
              {providersQuery.isError ? (
                <Typography.Text size="small" type="danger">{t('providerLoadFailed')}</Typography.Text>
              ) : (
                <Typography.Text size="small" type="tertiary">{t('providerHint')}</Typography.Text>
              )}
            </div>
            <div className="flex min-w-[260px] flex-1 flex-col gap-1">
              <Typography.Text size="small" type="secondary">{t('agentLabel')}</Typography.Text>
              <Select
                value={selectedAgentKey ?? undefined}
                optionList={agentOptions}
                placeholder={t('agentEmpty')}
                disabled={agents.length === 0 || sending}
                onChange={(value) => setChosenAgentKey(String(value))}
              />
              {agentsQuery.isError ? (
                <Typography.Text size="small" type="danger">{t('agentLoadFailed')}</Typography.Text>
              ) : (
                <Typography.Text size="small" type="tertiary">{t('agentHint')}</Typography.Text>
              )}
            </div>
          </div>
        }
      />

      {showProviderOnboarding ? <AiProviderOnboarding /> : null}

      {conversationsQuery.isError ? (
        <ErrorState
          kind="error"
          error={conversationsQuery.error}
          showHome={false}
          onRetry={() => void conversationsQuery.refetch()}
        />
      ) : null}

      {canUseWorkbench ? (
        <div className="grid min-h-[560px] flex-1 grid-cols-1 gap-4 lg:grid-cols-[300px_1fr]">
          <ConversationSidebar
            conversations={conversations}
            selectedId={selectedId}
            loading={conversationsQuery.isPending}
            loadingMore={conversationsQuery.isFetchingNextPage}
            hasMore={conversationsQuery.hasNextPage}
            canCreate={enabledProviders.length > 0 && agents.length > 0 && canCreateConversation}
            canRename={canRenameConversation}
            canDelete={canDeleteConversation}
            creating={createMutation.isPending}
            onCreate={() => createMutation.mutate()}
            onSelect={selectConversation}
            onRename={setRenameTarget}
            onDelete={confirmDelete}
            onLoadMore={() => void conversationsQuery.fetchNextPage()}
          />

          <Card className="flex min-h-[560px] min-w-0 flex-col" bodyStyle={{ display: 'flex', flexDirection: 'column', minHeight: 0, flex: 1 }}>
            <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto pb-4">
              {messagesQuery.isError ? (
                <ErrorState
                  kind="error"
                  error={messagesQuery.error}
                  onRetry={() => void messagesQuery.refetch()}
                  showHome={false}
                />
              ) : messagesQuery.isPending && selectedId ? (
                <Typography.Text type="tertiary">{t('loadingMore')}</Typography.Text>
              ) : messages.length === 0 && !draft && !pendingUserMessage ? (
                <Empty title={t('emptyMessages')} />
              ) : (
                messages.map((message) => <MessageBubble key={message.id} message={message} />)
              )}
              {messagesQuery.hasNextPage ? (
                <div className="flex justify-center">
                  <Button size="small" loading={messagesQuery.isFetchingNextPage} onClick={() => void messagesQuery.fetchNextPage()}>
                    {t('loadMore')}
                  </Button>
                </div>
              ) : null}
              {pendingUserMessage ? (
                <div className="flex justify-end">
                  <div className="max-w-[82%] rounded-lg bg-[var(--semi-color-primary-light-default)] p-3">
                    <Typography.Text strong size="small">{t('roles.user')}</Typography.Text>
                    <Typography.Text style={{ whiteSpace: 'pre-wrap', display: 'block' }}>{pendingUserMessage}</Typography.Text>
                  </div>
                </div>
              ) : null}
              {toolCalls.length > 0 ? (
                <div className="flex justify-start">
                  <div className="max-w-[82%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                    <ToolCallList calls={toolCalls} />
                  </div>
                </div>
              ) : null}
              {streamCitations.length > 0 ? (
                <div className="flex justify-start">
                  <div className="max-w-[82%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                    <CitationList citations={streamCitations} />
                  </div>
                </div>
              ) : null}
              {orderedSurfaces.map((surface) => (
                <div key={surface.surfaceId} className="flex justify-start">
                  <div className="max-w-[82%] min-w-[280px] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                    <A2uiRenderer surface={surface} onAction={handleCardAction} />
                  </div>
                </div>
              ))}
              {draft ? (
                <div className="flex justify-start">
                  <div className="max-w-[82%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                    <Typography.Text strong size="small">{t('roles.assistant')}</Typography.Text>
                    <div
                      className="text-sm leading-6 [&_img]:max-w-full [&_pre]:overflow-auto [&_pre]:rounded [&_pre]:bg-[var(--semi-color-fill-1)] [&_pre]:p-2"
                      // renderMarkdown 已过 DOMPurify，这里才能用 innerHTML。
                      dangerouslySetInnerHTML={{ __html: draftHtml }}
                    />
                    <Typography.Text type="tertiary" size="small">{t('sending')}</Typography.Text>
                  </div>
                </div>
              ) : null}
              {streamNotice ? (
                <div className="rounded border border-[var(--semi-color-warning)] bg-[var(--semi-color-warning-light-default)] p-3">
                  <Typography.Text type="warning">{streamNotice}</Typography.Text>
                  {retryTurn ? (
                    <Button
                      size="small"
                      className="ml-2"
                      disabled={sending}
                      onClick={() => void startStream(retryTurn.content, retryTurn.actionContext, retryTurn.idempotencyKey)}
                    >
                      {t('retry')}
                    </Button>
                  ) : null}
                </div>
              ) : null}
              {cardWarning ? (
                <div className="rounded border border-[var(--semi-color-danger)] bg-[var(--semi-color-danger-light-default)] p-3">
                  <Typography.Text type="danger">{t('invalidCard')}</Typography.Text>
                </div>
              ) : null}
              <div ref={bottomRef} />
            </div>

            {streamUsage ? (
              <div className="flex justify-end border-t border-[var(--semi-color-border)] pt-2">
                <Typography.Text type="tertiary" size="small">
                  {t('usage', { prompt: streamUsage.prompt_tokens, completion: streamUsage.completion_tokens })}
                </Typography.Text>
              </div>
            ) : null}
            <div className={`flex items-end gap-2 border-[var(--semi-color-border)] pt-3 ${streamUsage ? '' : 'border-t'}`}>
              <TextArea
                value={input}
                onChange={setInput}
                autosize={{ minRows: 2, maxRows: 6 }}
                placeholder={t('inputPlaceholder')}
                disabled={!selectedId || sending || !canChat}
                onKeyDown={(event) => {
                  if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                    event.preventDefault();
                    void startStream(input);
                  }
                }}
              />
              {sending ? (
                <Button type="danger" icon={<IconStop />} onClick={stopStream}>
                  {t('stop')}
                </Button>
              ) : (
                <Button theme="solid" type="primary" icon={<IconSend />} disabled={!selectedId || !input.trim() || !canChat} onClick={() => void startStream(input)}>
                  {t('send')}
                </Button>
              )}
            </div>
            {!canChat ? (
              <Typography.Text type="tertiary" size="small">{t('chatDenied')}</Typography.Text>
            ) : null}
          </Card>
        </div>
      ) : null}

      <RenameConversationModal
        key={renameTarget ? `${renameTarget.id}-open` : 'closed'}
        visible={renameTarget !== null}
        initialTitle={renameTarget?.title ?? ''}
        saving={renameMutation.isPending}
        onCancel={() => setRenameTarget(null)}
        onSave={(title) => {
          if (renameTarget) {
            renameMutation.mutate({ conversation: renameTarget, title });
          }
        }}
      />
    </div>
  );
}
