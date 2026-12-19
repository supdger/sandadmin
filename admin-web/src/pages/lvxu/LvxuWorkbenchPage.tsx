import { useEffect, useMemo, useRef, useState } from 'react';

import { IconPlus, IconSend, IconStop } from '@douyinfe/semi-icons';
import { Button, Card, Input, Select, Spin, Tag, TextArea, Toast, Typography } from '@douyinfe/semi-ui';
import { useInfiniteQuery, useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';

import {
  createAiConversation,
  listAiAgents,
  listAiConversations,
  listAiMessages,
  listAiProviderOptions,
  streamAiConversation,
  type AiCitation,
  type AiConversation,
  type AiMessage,
  type AiToolResultEvent,
  type AiToolStartEvent,
} from '@/api/v1/ai';
import { listKnowledgeCollections, type KnowledgeHit } from '@/api/v1/knowledge';
import { A2uiRenderer } from '@/components/a2ui/A2uiRenderer';
import { applyA2uiMessage } from '@/components/a2ui/surface';
import type { A2uiActionDispatch, A2uiSurfaceMap, JsonObject } from '@/components/a2ui/types';
import { validateA2uiEnvelope } from '@/components/a2ui/validate';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { renderMarkdown } from '@/lib/markdown';
import type { ToolCallProgress } from '@/pages/ai/workbench/ToolCallList';
import { LvxuCitationList } from './components/LvxuCitationList';
import { LvxuKnowledgePanel } from './components/LvxuKnowledgePanel';
import { LvxuMessageBubble } from './components/LvxuMessageBubble';
import { LvxuToolList } from './components/LvxuToolList';
import { LVXU_AGENT_KEY, LVXU_CASE_SCOPE, LVXU_STATUTE_SCOPE, type LvxuKnowledgeScope } from './lvxuDomain';

const PAGE_SIZE = 20;
const EMPTY_SURFACE_MAP: A2uiSurfaceMap = {};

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

function conversationTitle(conversation: AiConversation, fallback: string): string {
  return conversation.title || fallback;
}

/** 律序案件助手入口：左侧法规/案库检索，右侧锁定 lvxu.case_assistant 的对话工作台。 */
export function LvxuWorkbenchPage() {
  const { t } = useTranslation('lvxu');
  const [searchParams] = useSearchParams();
  const queryClient = useQueryClient();
  const canReadConversation = useCan('ai:conversation:index');
  const canCreateConversation = useCan(['ai:conversation:create', 'lvxu:assistant:chat']);
  const canChat = useCan(['ai:conversation:chat', 'lvxu:assistant:chat']);
  const canReadKnowledge = useCan('ai:knowledge:index');

  const [chosenConversationId, setChosenConversationId] = useState<string | null>(null);
  const [input, setInput] = useState('');
  const queryCaseNo = searchParams.get('case_no')?.trim() ?? '';
  // 多标签缓存会保留页面实例；新案号链接变化时必须替换旧上下文。
  const [caseNoState, setCaseNoState] = useState(() => ({ query: queryCaseNo, value: queryCaseNo }));
  if (caseNoState.query !== queryCaseNo) {
    setCaseNoState({ query: queryCaseNo, value: queryCaseNo });
  }
  const caseNo = caseNoState.value;
  const setCaseNo = (value: string) => {
    setCaseNoState((current) => ({ ...current, value }));
  };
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
  const streamAbort = useRef<AbortController | null>(null);
  const streamSequence = useRef(0);
  const bottomRef = useRef<HTMLDivElement | null>(null);

  const providersQuery = useQuery({
    queryKey: ['lvxu', 'ai-provider-options'],
    queryFn: listAiProviderOptions,
    retry: 1,
  });
  const enabledProviders = useMemo(() => providersQuery.data?.items ?? [], [providersQuery.data]);
  const selectedProvider = enabledProviders[0] ?? null;

  const agentsQuery = useQuery({
    queryKey: ['lvxu', 'ai-agents'],
    queryFn: listAiAgents,
    retry: 1,
  });
  const lvxuAgent = useMemo(
    () => (agentsQuery.data?.items ?? []).find((agent) => agent.key === LVXU_AGENT_KEY) ?? null,
    [agentsQuery.data],
  );

  const conversationsQuery = useInfiniteQuery({
    queryKey: ['lvxu', 'ai-conversations'],
    queryFn: ({ pageParam }) => listAiConversations({ cursor: pageParam, limit: PAGE_SIZE }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (lastPage) => lastPage.next_cursor ?? undefined,
    enabled: canReadConversation,
  });
  const conversations = useMemo(
    () =>
      (conversationsQuery.data?.pages ?? [])
        .flatMap((page) => page.items)
        .filter((conversation) => conversation.agent_key === LVXU_AGENT_KEY),
    [conversationsQuery.data],
  );
  const selectedId = chosenConversationId ?? conversations[0]?.id ?? null;

  const messagesQuery = useInfiniteQuery({
    queryKey: ['lvxu', 'ai-messages', selectedId],
    queryFn: ({ pageParam }) => listAiMessages(selectedId ?? '', { cursor: pageParam, limit: PAGE_SIZE }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (lastPage) => lastPage.next_cursor ?? undefined,
    enabled: selectedId !== null && canReadConversation,
  });
  const messages = useMemo(() => orderedMessages(messagesQuery.data?.pages), [messagesQuery.data]);
  const surfaces = selectedId ? (surfaceStore[selectedId] ?? EMPTY_SURFACE_MAP) : EMPTY_SURFACE_MAP;
  const orderedSurfaces = Object.values(surfaces);
  const draftHtml = useMemo(() => renderMarkdown(draft), [draft]);

  const knowledgeCollectionsQuery = useQuery({
    queryKey: ['lvxu', 'all-knowledge-collections'],
    queryFn: () => listKnowledgeCollections(),
    enabled: canReadKnowledge,
    retry: 1,
  });
  const collectionScopes = useMemo(() => {
    const entries = (knowledgeCollectionsQuery.data?.items ?? [])
      .filter((collection) => collection.scope === LVXU_STATUTE_SCOPE || collection.scope === LVXU_CASE_SCOPE)
      .map((collection) => [collection.id, collection.scope]);
    return Object.fromEntries(entries) as Record<string, string>;
  }, [knowledgeCollectionsQuery.data]);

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

  const refreshConversations = () => queryClient.invalidateQueries({ queryKey: ['lvxu', 'ai-conversations'] });

  const createMutation = useMutation({
    mutationFn: (title?: string) => {
      if (!selectedProvider) {
        throw new Error('provider missing');
      }
      return createAiConversation({
        provider_id: selectedProvider.id,
        agent_key: LVXU_AGENT_KEY,
        ...(title ? { title } : {}),
      });
    },
  });

  const finishCreate = async (title?: string): Promise<AiConversation> => {
    const conversation = await createMutation.mutateAsync(title);
    resetLiveConversation();
    setChosenConversationId(conversation.id);
    void refreshConversations();
    return conversation;
  };

  const handleCreateConversation = () => {
    finishCreate(t('newConversationTitle')).catch((error: unknown) => {
      Toast.error(adminErrorMessage(error, t('createFailed')));
    });
  };

  const startStream = async (
    conversationId: string,
    content: string,
    options?: { actionContext?: JsonObject; idempotencyKey?: string; clearInput?: boolean },
  ) => {
    const message = content.trim();
    if (!message || sending || !canChat) {
      return false;
    }
    const controller = new AbortController();
    const sequence = streamSequence.current + 1;
    streamSequence.current = sequence;
    streamAbort.current = controller;
    const alive = () => streamSequence.current === sequence && !controller.signal.aborted;
    const idempotencyKey = options?.idempotencyKey ?? crypto.randomUUID();
    setSending(true);
    if (options?.clearInput) {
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
      ...(options?.actionContext ? { actionContext: options.actionContext } : {}),
      idempotencyKey,
    };
    try {
      const result = await streamAiConversation(
        {
          conversation_id: conversationId,
          message,
          ...(options?.actionContext ? { action_context: options.actionContext } : {}),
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
        setStreamNotice(adminErrorMessage(error, t('sendFailed')));
        setRetryTurn(retry);
      }
    } finally {
      if (streamSequence.current === sequence) {
        setSending(false);
        streamAbort.current = null;
        setPendingUserMessage(null);
        await Promise.allSettled([
          queryClient.invalidateQueries({ queryKey: ['lvxu', 'ai-messages', conversationId] }),
          queryClient.invalidateQueries({ queryKey: ['lvxu', 'ai-conversations'] }),
        ]);
        if (streamSequence.current === sequence) {
          setStreamUsage(null);
          if (streamCompleted) {
            setStreamCitations([]);
          }
        }
      }
    }
    return true;
  };

  const sendMessage = async (
    content: string,
    options?: { actionContext?: JsonObject; idempotencyKey?: string; clearInput?: boolean },
  ): Promise<boolean> => {
    const message = content.trim();
    if (!message || sending || !canChat || !lvxuAgent) {
      return false;
    }
    let conversationId = selectedId;
    if (!conversationId) {
      if (!canCreateConversation) {
        setStreamNotice(t('createDenied'));
        return false;
      }
      try {
        const conversation = await finishCreate(message.slice(0, 32));
        conversationId = conversation.id;
      } catch (error) {
        Toast.error(adminErrorMessage(error, t('createFailed')));
        return false;
      }
    }
    return startStream(conversationId, message, options);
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
    void sendMessage(event.userMessage?.trim() || t('actionFallback'), { actionContext: context });
  };

  const handleQuickAsk = async () => {
    const text = caseNo.trim();
    if (!text) {
      return;
    }
    const sent = await sendMessage(t('quickAsk.template', { caseNo: text }));
    if (sent) {
      setCaseNo('');
    }
  };

  const handleQuote = (hit: KnowledgeHit, scope: LvxuKnowledgeScope) => {
    const quote = t('knowledge.quoteText', {
      index: hit.index,
      kind: scope === LVXU_STATUTE_SCOPE ? t('knowledge.scopes.statute') : t('knowledge.scopes.case'),
      title: hit.title,
      source: hit.source_uri,
      snippet: hit.snippet,
    });
    setInput((current) => (current.trim() ? `${quote}\n\n${current}` : quote));
    window.setTimeout(() => document.getElementById('lvxu-chat-input')?.focus(), 0);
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

  const conversationOptions = conversations.map((conversation) => ({
    value: conversation.id,
    label: conversationTitle(conversation, t('untitled')),
  }));
  const busy = sending || createMutation.isPending;
  const agentReady = lvxuAgent !== null;
  const providerReady = selectedProvider !== null;

  return (
    <div className="flex h-full flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <div className="flex flex-wrap items-center gap-2">
            <Tag color="blue">{t('lockedAgent', { agent: lvxuAgent?.title ?? LVXU_AGENT_KEY })}</Tag>
            {selectedProvider ? <Tag>{selectedProvider.name}</Tag> : null}
          </div>
        }
      />

      {agentsQuery.isPending || providersQuery.isPending ? (
        <div className="flex items-center gap-2"><Spin size="small" /><Typography.Text type="tertiary">{t('loadingConfig')}</Typography.Text></div>
      ) : null}
      {!agentsQuery.isPending && !agentReady ? (
        <div className="rounded border border-[var(--semi-color-warning)] bg-[var(--semi-color-warning-light-default)] p-3">
          <Typography.Text type="warning">{t('agentMissing')}</Typography.Text>
        </div>
      ) : null}
      {!providersQuery.isPending && !providerReady ? (
        <div className="rounded border border-[var(--semi-color-warning)] bg-[var(--semi-color-warning-light-default)] p-3">
          <Typography.Text type="warning">{t('providerMissing')}</Typography.Text>
        </div>
      ) : null}

      <div className="grid min-h-[620px] flex-1 grid-cols-1 gap-4 xl:grid-cols-[380px_minmax(0,1fr)]">
        <LvxuKnowledgePanel onQuote={handleQuote} />

        <Card className="flex min-h-[620px] min-w-0 flex-col" bodyStyle={{ display: 'flex', flexDirection: 'column', minHeight: 0, flex: 1 }}>
          <div className="mb-3 flex flex-wrap items-center gap-2 border-b border-[var(--semi-color-border)] pb-3">
            <Select
              value={selectedId ?? undefined}
              optionList={conversationOptions}
              placeholder={t('conversationPlaceholder')}
              disabled={!canReadConversation || conversations.length === 0 || sending}
              style={{ minWidth: 220, maxWidth: 360 }}
              onChange={(value) => {
                resetLiveConversation();
                setChosenConversationId(String(value));
              }}
            />
            <Button
              icon={<IconPlus />}
              loading={createMutation.isPending}
              disabled={!canCreateConversation || !agentReady || !providerReady || sending}
              onClick={handleCreateConversation}
            >
              {t('newConversation')}
            </Button>
            {conversationsQuery.hasNextPage ? (
              <Button size="small" theme="light" loading={conversationsQuery.isFetchingNextPage} onClick={() => void conversationsQuery.fetchNextPage()}>
                {t('loadMoreConversations')}
              </Button>
            ) : null}
          </div>

          <div className="mb-3 flex flex-wrap items-end gap-2 rounded bg-[var(--semi-color-fill-0)] p-3">
            <div className="flex min-w-56 flex-1 flex-col gap-1">
              <Typography.Text strong size="small">{t('quickAsk.label')}</Typography.Text>
              <Input
                value={caseNo}
                showClear
                placeholder={t('quickAsk.placeholder')}
                disabled={!canChat || !agentReady || !providerReady || busy}
                onChange={setCaseNo}
                onEnterPress={() => void handleQuickAsk()}
              />
            </div>
            <Button
              type="primary"
              theme="solid"
              disabled={!caseNo.trim() || !canChat || !agentReady || !providerReady || busy}
              onClick={() => void handleQuickAsk()}
            >
              {t('quickAsk.button')}
            </Button>
          </div>

          {conversationsQuery.isError && canReadConversation ? (
            <ErrorState
              kind="error"
              error={conversationsQuery.error}
              showHome={false}
              onRetry={() => void conversationsQuery.refetch()}
            />
          ) : (
            <>
              <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto pb-4">
                {messagesQuery.isPending && selectedId ? (
                  <Typography.Text type="tertiary">{t('loadingMessages')}</Typography.Text>
                ) : messages.length === 0 && !draft && !pendingUserMessage ? (
                  <Empty title={t('emptyMessages')} description={t('emptyMessagesDesc')} />
                ) : (
                  messages.map((message) => (
                    <LvxuMessageBubble key={message.id} message={message} collectionScopes={collectionScopes} />
                  ))
                )}
                {messagesQuery.hasNextPage ? (
                  <div className="flex justify-center">
                    <Button size="small" loading={messagesQuery.isFetchingNextPage} onClick={() => void messagesQuery.fetchNextPage()}>
                      {t('loadMoreMessages')}
                    </Button>
                  </div>
                ) : null}
                {pendingUserMessage ? (
                  <div className="flex justify-end">
                    <div className="max-w-[88%] rounded-lg bg-[var(--semi-color-primary-light-default)] p-3">
                      <Typography.Text strong size="small">{t('roles.user')}</Typography.Text>
                      <Typography.Text style={{ whiteSpace: 'pre-wrap', display: 'block' }}>{pendingUserMessage}</Typography.Text>
                    </div>
                  </div>
                ) : null}
                {toolCalls.length > 0 ? (
                  <div className="flex justify-start">
                    <div className="max-w-[88%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                      <LvxuToolList calls={toolCalls} />
                    </div>
                  </div>
                ) : null}
                {streamCitations.length > 0 ? (
                  <div className="flex justify-start">
                    <div className="max-w-[88%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                      <LvxuCitationList citations={streamCitations} collectionScopes={collectionScopes} />
                    </div>
                  </div>
                ) : null}
                {orderedSurfaces.map((surface) => (
                  <div key={surface.surfaceId} className="flex justify-start">
                    <div className="max-w-[88%] min-w-[280px] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
                      <A2uiRenderer surface={surface} onAction={handleCardAction} />
                    </div>
                  </div>
                ))}
                {draft ? (
                  <div className="flex justify-start">
                    <div className="max-w-[88%] rounded-lg bg-[var(--semi-color-fill-0)] p-3">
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
                        onClick={() =>
                          void sendMessage(retryTurn.content, {
                            ...(retryTurn.actionContext ? { actionContext: retryTurn.actionContext } : {}),
                            idempotencyKey: retryTurn.idempotencyKey,
                          })
                        }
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
                  id="lvxu-chat-input"
                  value={input}
                  onChange={setInput}
                  autosize={{ minRows: 2, maxRows: 6 }}
                  placeholder={t('inputPlaceholder')}
                  disabled={!canChat || !agentReady || !providerReady || sending}
                  onKeyDown={(event) => {
                    if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
                      event.preventDefault();
                      void sendMessage(input, { clearInput: true });
                    }
                  }}
                />
                {sending ? (
                  <Button type="danger" icon={<IconStop />} onClick={stopStream}>
                    {t('stop')}
                  </Button>
                ) : (
                  <Button
                    theme="solid"
                    type="primary"
                    icon={<IconSend />}
                    disabled={!input.trim() || !canChat || !agentReady || !providerReady}
                    onClick={() => void sendMessage(input, { clearInput: true })}
                  >
                    {t('send')}
                  </Button>
                )}
              </div>
              {!canChat ? (
                <Typography.Text type="tertiary" size="small">{t('chatDenied')}</Typography.Text>
              ) : null}
            </>
          )}
        </Card>
      </div>
    </div>
  );
}
