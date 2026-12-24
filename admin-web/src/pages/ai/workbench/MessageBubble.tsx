import { useMemo } from 'react';

import { Collapse, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { AiKnowledgeReference, AiMessage } from '@/api/v1/ai';
import { formatDateTime } from '@/lib/format';
import { renderMarkdown } from '@/lib/markdown';

function knowledgeReferences(message: AiMessage): AiKnowledgeReference[] {
  const raw = message.references ?? message.knowledge_references ?? message.sources ?? message.knowledge_sources ?? message.citations ?? [];
  return raw
    .map((item) => {
      const value = item as AiKnowledgeReference & {
        name?: string;
        source_title?: string;
        document_title?: string;
        excerpt?: string;
        snippet?: string;
        source_name?: string;
      };
      const title = value.title || value.source_title || value.document_title || value.name || '';
      return {
        ...(value.id ? { id: value.id } : {}),
        title,
        summary: value.summary || value.excerpt || value.snippet || '',
        source: value.source || value.source_name || '',
        ...(value.url && /^https?:\/\//i.test(value.url) ? { url: value.url } : {}),
      };
    })
    .filter((item) => item.title.trim() !== '');
}

export interface MessageBubbleProps {
  message: AiMessage;
}

export function MessageBubble({ message }: MessageBubbleProps) {
  const { t } = useTranslation('ai');
  const isUser = message.role === 'user';
  const html = useMemo(() => renderMarkdown(message.content), [message.content]);
  const references = knowledgeReferences(message);
  const usage = message.prompt_tokens + message.completion_tokens;

  return (
    <div className={`flex ${isUser ? 'justify-end' : 'justify-start'}`}>
      <div className={`max-w-[82%] rounded-lg p-3 ${isUser ? 'bg-[var(--semi-color-primary-light-default)]' : 'bg-[var(--semi-color-fill-0)]'}`}>
        <div className="mb-1 flex flex-wrap items-center gap-2">
          <Typography.Text strong size="small">{t(`roles.${message.role}`, { defaultValue: message.role })}</Typography.Text>
          <Typography.Text type="tertiary" size="small">{formatDateTime(message.create_time)}</Typography.Text>
          {usage > 0 ? <Tag size="small">{t('usage', { prompt: message.prompt_tokens, completion: message.completion_tokens })}</Tag> : null}
        </div>
        <div
          className="text-sm leading-6 [&_img]:max-w-full [&_pre]:overflow-auto [&_pre]:rounded [&_pre]:bg-[var(--semi-color-fill-1)] [&_pre]:p-2"
          // renderMarkdown 已过 DOMPurify，这里才能用 innerHTML。
          dangerouslySetInnerHTML={{ __html: html }}
        />
        {references.length > 0 ? (
          <div className="mt-2">
            <Collapse>
              <Collapse.Panel itemKey="references" header={t('knowledge', { count: references.length })}>
                <div className="flex flex-col gap-2">
                  {references.map((reference, index) => (
                    <div key={reference.id ?? `${reference.title}-${index}`} className="rounded border border-[var(--semi-color-border)] p-2">
                      <div className="flex items-center gap-2">
                        <Tag color="blue" size="small">{index + 1}</Tag>
                        <Typography.Text strong size="small">{reference.title}</Typography.Text>
                      </div>
                      <Typography.Text size="small" type="secondary" style={{ display: 'block', marginTop: 4 }}>
                        {reference.summary || t('knowledgeEmpty')}
                      </Typography.Text>
                      {reference.source ? <Typography.Text size="small" type="tertiary">{reference.source}</Typography.Text> : null}
                      {reference.url ? (
                        <a className="block truncate text-xs text-[var(--semi-color-link)]" href={reference.url} target="_blank" rel="noreferrer">
                          {reference.url}
                        </a>
                      ) : null}
                    </div>
                  ))}
                </div>
              </Collapse.Panel>
            </Collapse>
          </div>
        ) : null}
      </div>
    </div>
  );
}
