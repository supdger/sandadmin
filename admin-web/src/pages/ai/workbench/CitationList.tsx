import { useState } from 'react';

import { Button, Collapse, Modal, Spin, Tag, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import type { AiCitation } from '@/api/v1/ai';
import { readKnowledgeChunk } from '@/api/v1/knowledge';
import { AdminErrorNotice } from '@/components/AdminErrorNotice';
import { adminErrorMessage } from '@/lib/adminError';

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
  const [chosenCitation, setChosenCitation] = useState<AiCitation | null>(null);
  const chunkId = chosenCitation?.chunk_id ?? '';
  const detailQuery = useQuery({
    queryKey: ['ai', 'knowledge-chunk', chunkId],
    queryFn: () => readKnowledgeChunk(chunkId),
    enabled: chunkId !== '',
    retry: 1,
  });

  if (citations.length === 0) {
    return null;
  }

  const detail = detailQuery.data;
  const detailHref = detail ? safeSourceHref(detail.source_uri) : null;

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
                    {citation.chunk_id ? (
                      <Button size="small" theme="borderless" type="primary" onClick={() => setChosenCitation(citation)}>
                        {t('viewOriginal')}
                      </Button>
                    ) : null}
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

      <Modal
        title={t('originalTitle')}
        visible={chosenCitation !== null}
        onCancel={() => setChosenCitation(null)}
        footer={null}
        width={720}
      >
        {detailQuery.isPending ? (
          <div className="flex justify-center py-8"><Spin /></div>
        ) : detailQuery.isError ? (
          <AdminErrorNotice
            error={detailQuery.error}
            onRetry={() => void detailQuery.refetch()}
            fallback={<Typography.Text type="danger">{adminErrorMessage(detailQuery.error, t('originalFailed'))}</Typography.Text>}
          />
        ) : detail ? (
          <div className="flex flex-col gap-3">
            <div className="flex flex-wrap gap-x-5 gap-y-1">
              <Typography.Text type="secondary">
                {t('collectionLabel')}：{detail.collection_title}（{detail.scope}）
              </Typography.Text>
              <Typography.Text type="secondary">
                {t('documentLabel')}：{detail.document_title}
              </Typography.Text>
              <Typography.Text type="secondary">
                {t('chunkLabel')}：{detail.seq + 1}
              </Typography.Text>
            </div>
            <div className="max-h-[420px] overflow-y-auto whitespace-pre-wrap rounded bg-[var(--semi-color-fill-0)] p-3 text-sm leading-6">
              {detail.content}
            </div>
            {detail.source_uri ? (
              detailHref ? (
                <a className="text-sm text-[var(--semi-color-link)]" href={detailHref} target="_blank" rel="noreferrer">
                  {detail.source_uri}
                </a>
              ) : (
                <Typography.Text type="tertiary" size="small">{detail.source_uri}</Typography.Text>
              )
            ) : null}
          </div>
        ) : null}
      </Modal>
    </div>
  );
}
