import { useState } from 'react';

import { IconSearch } from '@douyinfe/semi-icons';
import { Banner, Button, Card, Input, Select, Spin, Tag, Typography } from '@douyinfe/semi-ui';
import { useMutation, useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { listKnowledgeCollections, searchKnowledge, type KnowledgeHit } from '@/api/v1/knowledge';
import { Empty } from '@/components/Empty';
import { HighlightText } from '@/components/common/HighlightText';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { LVXU_CASE_SCOPE, LVXU_STATUTE_SCOPE, type LvxuKnowledgeScope } from '../lvxuDomain';

export interface LvxuKnowledgePanelProps {
  onQuote: (hit: KnowledgeHit, scope: LvxuKnowledgeScope) => void;
}

function scopeLabel(scope: LvxuKnowledgeScope, t: (key: string) => string): string {
  return scope === LVXU_STATUTE_SCOPE ? t('knowledge.scopes.statute') : t('knowledge.scopes.case');
}

/** 律序知识库快捷检索：只保留法条/案卷两个作用域，结果可一键送进右侧输入框。 */
export function LvxuKnowledgePanel({ onQuote }: LvxuKnowledgePanelProps) {
  const { t } = useTranslation('lvxu');
  const canSearch = useCan('ai:knowledge:search');
  const canReadCollections = useCan('ai:knowledge:index');
  const [scope, setScope] = useState<LvxuKnowledgeScope>(LVXU_STATUTE_SCOPE);
  const [queryText, setQueryText] = useState('');
  const [submittedText, setSubmittedText] = useState('');

  const collectionsQuery = useQuery({
    queryKey: ['lvxu', 'knowledge-collections', scope],
    queryFn: () => listKnowledgeCollections(scope),
    enabled: canReadCollections,
    retry: 1,
  });

  const search = useMutation({
    mutationFn: searchKnowledge,
  });

  const handleScopeChange = (value: unknown) => {
    const next = String(value) === LVXU_CASE_SCOPE ? LVXU_CASE_SCOPE : LVXU_STATUTE_SCOPE;
    setScope(next);
    search.reset();
    setSubmittedText('');
  };

  const handleSearch = () => {
    const text = queryText.trim();
    if (!text || !canSearch) {
      return;
    }
    setSubmittedText(text);
    search.mutate({ scope, query: text, limit: 5 });
  };

  const collections = collectionsQuery.data?.items ?? [];

  return (
    <Card className="flex min-h-[560px] flex-col" title={t('knowledge.title')}>
      <div className="flex min-h-0 flex-1 flex-col gap-3">
        <Typography.Text type="secondary" size="small">{t('knowledge.subtitle')}</Typography.Text>
        {!canSearch ? (
          <Banner type="warning" fullMode={false} description={t('knowledge.noPermission')} closeIcon={null} />
        ) : null}

        <div className="flex flex-wrap items-end gap-2">
          <div className="flex flex-col gap-1">
            <Typography.Text strong size="small">{t('knowledge.scopeLabel')}</Typography.Text>
            <Select
              value={scope}
              style={{ width: 150 }}
              disabled={!canSearch}
              onChange={handleScopeChange}
              optionList={[
                { value: LVXU_STATUTE_SCOPE, label: t('knowledge.scopes.statute') },
                { value: LVXU_CASE_SCOPE, label: t('knowledge.scopes.case') },
              ]}
            />
          </div>
          <div className="flex min-w-48 flex-1 flex-col gap-1">
            <Typography.Text strong size="small">{t('knowledge.queryLabel')}</Typography.Text>
            <Input
              value={queryText}
              showClear
              disabled={!canSearch}
              placeholder={t('knowledge.queryPlaceholder')}
              onChange={setQueryText}
              onEnterPress={handleSearch}
            />
          </div>
          <Button
            type="primary"
            theme="solid"
            icon={<IconSearch />}
            loading={search.isPending}
            disabled={!canSearch || !queryText.trim()}
            onClick={handleSearch}
          >
            {t('knowledge.search')}
          </Button>
        </div>

        <div className="flex flex-wrap items-center gap-2">
          <Typography.Text type="tertiary" size="small">{t('knowledge.collections')}</Typography.Text>
          {!canReadCollections ? (
            <Typography.Text type="tertiary" size="small">{t('knowledge.collectionsDenied')}</Typography.Text>
          ) : collectionsQuery.isPending ? (
            <Spin size="small" />
          ) : collectionsQuery.isError ? (
            <Typography.Text type="danger" size="small">{t('knowledge.collectionsFailed')}</Typography.Text>
          ) : collections.length === 0 ? (
            <Typography.Text type="tertiary" size="small">{t('knowledge.collectionsEmpty')}</Typography.Text>
          ) : (
            collections.map((collection) => (
              <Tag key={collection.id} size="small" color={collection.status === 1 ? 'blue' : 'red'}>
                {collection.title}
              </Tag>
            ))
          )}
        </div>

        {search.isError ? (
          <div className="rounded border border-[var(--semi-color-danger)] bg-[var(--semi-color-danger-light-default)] p-2">
            <Typography.Text type="danger" size="small">
              {adminErrorMessage(search.error, t('knowledge.searchFailed'))}
            </Typography.Text>
            <Button size="small" className="ml-2" onClick={handleSearch}>
              {t('knowledge.retry')}
            </Button>
          </div>
        ) : null}

        <div className="min-h-0 flex-1 overflow-y-auto pr-1">
          {search.isSuccess ? (
            search.data.hits.length === 0 ? (
              <Empty title={t('knowledge.empty')} description={t('knowledge.emptyDesc')} />
            ) : (
              <div className="flex flex-col gap-2">
                {search.data.hits.map((hit) => (
                  <div key={`${hit.document_id}-${hit.chunk_id}-${hit.index}`} className="rounded border border-[var(--semi-color-border)] p-3">
                    <div className="mb-2 flex flex-wrap items-center gap-2">
                      <Tag color="blue" size="small">[{hit.index}]</Tag>
                      <Tag color={scope === LVXU_STATUTE_SCOPE ? 'blue' : 'green'} size="small">
                        {scopeLabel(scope, t)}
                      </Tag>
                      <Typography.Text strong size="small" ellipsis={{ rows: 1, showTooltip: true }} style={{ flex: 1 }}>
                        {hit.title}
                      </Typography.Text>
                    </div>
                    <Typography.Paragraph size="small" style={{ whiteSpace: 'pre-wrap' }}>
                      <HighlightText text={hit.snippet} keyword={submittedText} />
                    </Typography.Paragraph>
                    <div className="mb-2 flex flex-col gap-1">
                      <Typography.Text type="tertiary" size="small">{t('knowledge.sourcePath')}</Typography.Text>
                      <Typography.Text code size="small" className="break-all">{hit.source_uri}</Typography.Text>
                    </div>
                    <div className="flex items-center justify-between gap-2">
                      <Typography.Text type="tertiary" size="small">
                        {t('knowledge.score', { score: hit.score.toFixed(2) })}
                      </Typography.Text>
                      <Button size="small" theme="light" onClick={() => onQuote(hit, scope)}>
                        {t('knowledge.quote')}
                      </Button>
                    </div>
                  </div>
                ))}
              </div>
            )
          ) : (
            <Empty title={t('knowledge.initial')} description={t('knowledge.initialDesc')} />
          )}
        </div>
      </div>
    </Card>
  );
}
