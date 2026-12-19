import { useMemo } from 'react';

import { Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { AiMessage } from '@/api/v1/ai';
import { formatDateTime } from '@/lib/format';
import { renderMarkdown } from '@/lib/markdown';
import { CitationList } from './CitationList';

export interface MessageBubbleProps {
  message: AiMessage;
}

export function MessageBubble({ message }: MessageBubbleProps) {
  const { t } = useTranslation('ai');
  const isUser = message.role === 'user';
  const html = useMemo(() => renderMarkdown(message.content), [message.content]);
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
        <CitationList citations={message.citations ?? []} />
      </div>
    </div>
  );
}
