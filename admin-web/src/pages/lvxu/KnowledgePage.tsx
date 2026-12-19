import { useEffect, useMemo, useState } from 'react';

import { IconPlus, IconRefresh, IconSearch } from '@douyinfe/semi-icons';
import { Button, Card, Input, Pagination, Radio, Table, Tag, Typography } from '@douyinfe/semi-ui';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { searchKnowledge, type KnowledgeHit } from '@/api/v1/knowledge';
import {
  listLvxuKnowledgeDocuments,
  type LvxuKnowledgeDocument,
} from '@/api/v1/lvxuKnowledge';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { HighlightText } from '@/components/common/HighlightText';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { LVXU_CASE_SCOPE, LVXU_STATUTE_SCOPE, type LvxuKnowledgeScope } from './lvxuDomain';
import { KnowledgeDocumentDrawer } from './knowledge/KnowledgeDocumentDrawer';

const PAGE_SIZE = 10;
const SEARCH_LIMIT = 5;

function resolveChunkStateColor(state: string): TagColor {
  if (state === 'succeeded') return 'green';
  if (state === 'failed') return 'red';
  if (state === 'processing') return 'blue';
  return 'orange';
}

/** 律序法规与案卷库：左侧做录入和切片状态管理，右侧即用即查检索效果。 */
export function KnowledgePage() {
  const { t } = useTranslation('lvxu');
  const queryClient = useQueryClient();
  const canCreate = useCan('lvxu:knowledge:create');
  const canSearch = useCan('ai:knowledge:search');

  const [scope, setScope] = useState<LvxuKnowledgeScope>(LVXU_STATUTE_SCOPE);
  const [keywordInput, setKeywordInput] = useState('');
  const [keyword, setKeyword] = useState('');
  const [page, setPage] = useState(1);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [searchText, setSearchText] = useState('');
  const [submittedQuery, setSubmittedQuery] = useState('');

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setKeyword(keywordInput.trim());
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [keywordInput]);

  const documentsQuery = useQuery({
    queryKey: ['lvxu', 'knowledge-documents', { scope, keyword, page }],
    queryFn: () =>
      listLvxuKnowledgeDocuments({ scope, keyword: keyword || undefined, page, page_size: PAGE_SIZE }),
    placeholderData: (previous) => previous,
  });
  const rows = useMemo(() => documentsQuery.data?.items ?? [], [documentsQuery.data]);
  const total = documentsQuery.data?.total ?? 0;

  const searchMutation = useMutation({
    mutationFn: searchKnowledge,
  });
  const hits = searchMutation.data?.hits ?? [];

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['lvxu', 'knowledge-documents'] });
  };

  const runSearch = () => {
    const query = searchText.trim();
    if (!query || !canSearch) {
      return;
    }
    setSubmittedQuery(query);
    searchMutation.mutate({ scope: scope, query, limit: SEARCH_LIMIT });
  };

  const resolveChunkStateLabel = (state: string) => {
    const key = `knowledgeAdmin.chunkStates.${state}`;
    const label = t(key);
    return label === key ? state : label;
  };

  const columns: ColumnProps<LvxuKnowledgeDocument>[] = [
    {
      title: t('knowledgeAdmin.columns.title'),
      dataIndex: 'title',
      render: (value, item) => (
        <div className="flex min-w-0 flex-col">
          <Typography.Text strong ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
          <Typography.Text type="tertiary" size="small" ellipsis={{ showTooltip: true }}>
            {item.source_uri || t('knowledgeAdmin.noSourceUri')}
          </Typography.Text>
        </div>
      ),
    },
    {
      title: t('knowledgeAdmin.columns.sourceKey'),
      dataIndex: 'source_key',
      render: (value) => (
        <Typography.Text code ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
      ),
    },
    {
      title: t('knowledgeAdmin.columns.chunkState'),
      dataIndex: 'chunk_state',
      width: 150,
      render: (value, item) => {
        const state = String(value ?? '');
        return (
          <div className="flex flex-col gap-1">
            <div className="flex items-center gap-1">
              <Tag color={resolveChunkStateColor(state)}>{resolveChunkStateLabel(state)}</Tag>
              <Typography.Text type="tertiary" size="small">
                {t('knowledgeAdmin.chunkCount', { count: item.chunk_count })}
              </Typography.Text>
            </div>
            {item.error_message ? (
              <Typography.Text type="danger" size="small" ellipsis={{ showTooltip: true }}>
                {item.error_message}
              </Typography.Text>
            ) : null}
          </div>
        );
      },
    },
    {
      title: t('knowledgeAdmin.columns.updateTime'),
      dataIndex: 'update_time',
      width: 150,
      render: (value) => <Typography.Text type="tertiary">{formatDateTime(String(value ?? ''))}</Typography.Text>,
    },
  ];

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <PageHeader
        title={t('knowledgeAdmin.title')}
        subtitle={t('knowledgeAdmin.subtitle')}
        extra={
          <div className="flex flex-wrap items-center gap-2">
            <Button icon={<IconRefresh />} loading={documentsQuery.isFetching} onClick={refresh}>
              {t('knowledgeAdmin.actions.refresh')}
            </Button>
            {canCreate ? (
              <Button type="primary" theme="solid" icon={<IconPlus />} onClick={() => setDrawerOpen(true)}>
                {t('knowledgeAdmin.actions.create')}
              </Button>
            ) : null}
          </div>
        }
      />

      <div className="grid min-w-0 grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_360px]">
        <div className="flex min-w-0 flex-col gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <Radio.Group
              type="button"
              value={scope}
              onChange={(event) => {
                setScope(event.target.value as LvxuKnowledgeScope);
                setPage(1);
                searchMutation.reset();
                setSubmittedQuery('');
              }}
            >
              <Radio value={LVXU_STATUTE_SCOPE}>{t('knowledgeAdmin.categories.statute')}</Radio>
              <Radio value={LVXU_CASE_SCOPE}>{t('knowledgeAdmin.categories.case')}</Radio>
            </Radio.Group>
            <Input
              prefix={<IconSearch />}
              value={keywordInput}
              showClear
              placeholder={t('knowledgeAdmin.searchPlaceholder')}
              onChange={setKeywordInput}
              style={{ width: 300, maxWidth: '100%' }}
            />
          </div>

          {documentsQuery.isError ? (
            <ErrorState kind="error" error={documentsQuery.error} showHome={false} onRetry={() => void documentsQuery.refetch()} />
          ) : (
            <>
              <div className="min-w-0 overflow-x-auto">
                <Table<LvxuKnowledgeDocument>
                  columns={columns}
                  dataSource={rows}
                  rowKey="id"
                  loading={documentsQuery.isPending}
                  pagination={false}
                  empty={
                    <Empty
                      title={keyword ? t('knowledgeAdmin.emptyFilteredTitle') : t('knowledgeAdmin.emptyTitle')}
                      description={keyword ? t('knowledgeAdmin.emptyFilteredDesc') : t('knowledgeAdmin.emptyDesc')}
                    />
                  }
                />
              </div>
              <div className="flex justify-end">
                <Pagination total={total} currentPage={page} pageSize={PAGE_SIZE} showTotal onChange={setPage} />
              </div>
            </>
          )}
        </div>

        <Card className="min-w-0 self-start" title={t('knowledgeAdmin.searchPanel.title')}>
          <div className="flex flex-col gap-3">
            <Typography.Text type="tertiary" size="small">
              {t('knowledgeAdmin.searchPanel.subtitle', {
                category: scope === LVXU_STATUTE_SCOPE ? t('knowledgeAdmin.categories.statute') : t('knowledgeAdmin.categories.case'),
              })}
            </Typography.Text>
            <Input
              value={searchText}
              showClear
              placeholder={t('knowledgeAdmin.searchPanel.placeholder')}
              disabled={!canSearch}
              onChange={setSearchText}
              onEnterPress={runSearch}
            />
            <Button type="primary" theme="solid" loading={searchMutation.isPending} disabled={!canSearch || !searchText.trim()} onClick={runSearch}>
              {t('knowledgeAdmin.searchPanel.button')}
            </Button>
            {!canSearch ? (
              <Typography.Text type="warning" size="small">{t('knowledgeAdmin.searchPanel.noPermission')}</Typography.Text>
            ) : null}
            {searchMutation.isError ? (
              <Typography.Text type="danger" size="small">
                {adminErrorMessage(searchMutation.error, t('knowledgeAdmin.searchPanel.failed'))}
              </Typography.Text>
            ) : null}
            {hits.length > 0 ? (
              <div className="flex flex-col gap-3">
                {hits.map((hit: KnowledgeHit) => (
                  <div key={`${hit.document_id}-${hit.chunk_id}`} className="rounded border border-[var(--semi-color-border)] p-3">
                    <div className="mb-1 flex flex-wrap items-center gap-2">
                      <Typography.Text strong>{hit.title}</Typography.Text>
                      <Tag size="small" color="blue">{hit.score.toFixed(4)}</Tag>
                    </div>
                    <Typography.Paragraph size="small" style={{ marginBottom: 8 }}>
                      <HighlightText text={hit.snippet} keyword={submittedQuery} />
                    </Typography.Paragraph>
                    <Typography.Text type="tertiary" size="small" ellipsis={{ showTooltip: true }}>
                      {t('knowledgeAdmin.searchPanel.source')}: {hit.source_uri}
                    </Typography.Text>
                  </div>
                ))}
              </div>
            ) : searchMutation.isSuccess ? (
              <Empty title={t('knowledgeAdmin.searchPanel.empty')} description={t('knowledgeAdmin.searchPanel.emptyDesc')} />
            ) : (
              <div className="rounded bg-[var(--semi-color-fill-0)] p-3">
                <Typography.Text type="tertiary" size="small">{t('knowledgeAdmin.searchPanel.initial')}</Typography.Text>
              </div>
            )}
          </div>
        </Card>
      </div>

      <KnowledgeDocumentDrawer
        visible={drawerOpen}
        defaultScope={scope}
        onClose={() => setDrawerOpen(false)}
        onSaved={refresh}
      />
    </div>
  );
}
