import { useState } from 'react';

import { Button, Tag, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { AiCitation } from '@/api/v1/ai';
import { LVXU_CASE_SCOPE, LVXU_STATUTE_SCOPE, type LvxuKnowledgeScope } from '../lvxuDomain';

function citationKey(citation: AiCitation): string {
  return `${citation.index}-${citation.collection_id}-${citation.document_id}-${citation.chunk_id}`;
}

function inferScope(citation: AiCitation, collectionScopes: Record<string, string>): LvxuKnowledgeScope | null {
  const registered = collectionScopes[citation.collection_id];
  if (registered === LVXU_STATUTE_SCOPE || registered === LVXU_CASE_SCOPE) {
    return registered;
  }
  const source = citation.source_uri.toLowerCase();
  if (source.includes('/statute/') || source.includes('lvxu://statute/')) {
    return LVXU_STATUTE_SCOPE;
  }
  if (source.includes('/case/') || source.includes('lvxu://case/')) {
    return LVXU_CASE_SCOPE;
  }
  return null;
}

export interface LvxuCitationListProps {
  citations: AiCitation[];
  collectionScopes: Record<string, string>;
}

/** 律序对话引用来源：角标一键展开法条原文或案卷摘要，不跳转打断当前对话。 */
export function LvxuCitationList({ citations, collectionScopes }: LvxuCitationListProps) {
  const { t } = useTranslation('lvxu');
  const [openKey, setOpenKey] = useState<string | null>(null);

  if (citations.length === 0) {
    return null;
  }

  const active = citations.find((citation) => citationKey(citation) === openKey) ?? null;
  const activeScope = active ? inferScope(active, collectionScopes) : null;

  return (
    <div className="mt-2 flex flex-col gap-2">
      <div className="flex flex-wrap items-center gap-1" aria-label={t('sources.label')}>
        {citations.map((citation) => {
          const key = citationKey(citation);
          const open = key === openKey;
          return (
            <Button
              key={key}
              size="small"
              theme={open ? 'solid' : 'light'}
              type={open ? 'primary' : 'tertiary'}
              aria-expanded={open}
              onClick={() => setOpenKey(open ? null : key)}
            >
              [{citation.index}]
            </Button>
          );
        })}
      </div>
      {active ? (
        <div className="rounded border border-[var(--semi-color-border)] bg-[var(--semi-color-bg-1)] p-3">
          <div className="mb-2 flex flex-wrap items-center gap-2">
            <Tag color={activeScope === LVXU_STATUTE_SCOPE ? 'blue' : activeScope === LVXU_CASE_SCOPE ? 'green' : 'grey'} size="small">
              {activeScope === LVXU_STATUTE_SCOPE
                ? t('sources.statute')
                : activeScope === LVXU_CASE_SCOPE
                  ? t('sources.case')
                  : t('sources.other')}
            </Tag>
            <Typography.Text strong size="small">{active.title}</Typography.Text>
            <Typography.Text type="tertiary" size="small">
              {t('sources.score', { score: active.score.toFixed(2) })}
            </Typography.Text>
          </div>
          <Typography.Paragraph size="small" style={{ marginBottom: 8, whiteSpace: 'pre-wrap' }}>
            {active.snippet || t('sources.empty')}
          </Typography.Paragraph>
          <div className="flex flex-col gap-1">
            <Typography.Text type="tertiary" size="small">{t('sources.path')}</Typography.Text>
            <Typography.Text code size="small" className="break-all">
              {active.source_uri}
            </Typography.Text>
          </div>
        </div>
      ) : null}
    </div>
  );
}
