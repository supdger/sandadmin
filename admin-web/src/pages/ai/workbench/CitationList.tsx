import { Collapse, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { AiCitation } from '@/api/v1/ai';

function safeSourceHref(sourceUri: string): string | null {
  if (/^https?:\/\//i.test(sourceUri)) {
    return sourceUri;
  }
  if (sourceUri.startsWith('/') && !sourceUri.startsWith('//')) {
    return sourceUri;
  }
  return null;
}

export interface CitationListProps {
  citations: AiCitation[];
}

export function CitationList({ citations }: CitationListProps) {
  const { t } = useTranslation('ai');
  if (citations.length === 0) {
    return null;
  }

  return (
    <div className="mt-2">
      <Collapse>
        <Collapse.Panel itemKey="citations" header={t('knowledge', { count: citations.length })}>
          <div className="flex flex-col gap-2">
            {citations.map((citation) => {
              const href = safeSourceHref(citation.source_uri);
              return (
                <div key={`${citation.index}-${citation.document_id}-${citation.chunk_id}`} className="rounded border border-[var(--semi-color-border)] p-2">
                  <div className="flex flex-wrap items-center gap-2">
                    <Tag color="blue" size="small">{citation.index}</Tag>
                    <Typography.Text strong size="small">{citation.title}</Typography.Text>
                    <Typography.Text type="tertiary" size="small">{t('knowledgeScore', { score: citation.score.toFixed(2) })}</Typography.Text>
                  </div>
                  <Typography.Text size="small" type="secondary" style={{ display: 'block', marginTop: 4 }}>
                    {citation.snippet || t('knowledgeEmpty')}
                  </Typography.Text>
                  {citation.source_uri ? (
                    href ? (
                      <a className="block truncate text-xs text-[var(--semi-color-link)]" href={href} target="_blank" rel="noreferrer">
                        {citation.source_uri}
                      </a>
                    ) : (
                      <Typography.Text className="block truncate" size="small" type="tertiary">{citation.source_uri}</Typography.Text>
                    )
                  ) : null}
                </div>
              );
            })}
          </div>
        </Collapse.Panel>
      </Collapse>
    </div>
  );
}
