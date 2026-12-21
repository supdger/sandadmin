import { useMemo, useState } from 'react';

import {
  Banner,
  Button,
  Card,
  Input,
  Select,
  Table,
  Tag,
  TextArea,
  Typography,
} from '@douyinfe/semi-ui';
import { IconRefresh, IconSearch } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listAiProviderOptions } from '@/api/v1/ai';
import {
  listKnowledgeCollections,
  searchKnowledge,
  type KnowledgeCollection,
  type KnowledgeFilters,
  type KnowledgeHit,
} from '@/api/v1/knowledge';
import { AdminErrorNotice } from '@/components/AdminErrorNotice';
import { AiProviderOnboarding } from '@/components/ai/AiProviderOnboarding';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';

import { highlightKeywords } from './highlightText';
import { KnowledgeDocumentPanel } from './KnowledgeDocumentPanel';

const LIMIT_OPTIONS = [5, 10, 20];

function parseFilters(text: string): KnowledgeFilters | null {
  const trimmed = text.trim();
  if (trimmed === '') {
    return {};
  }
  let parsed: unknown;
  try {
    parsed = JSON.parse(trimmed);
  } catch {
    return null;
  }
  if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) {
    return null;
  }
  const result: KnowledgeFilters = {};
  for (const [key, value] of Object.entries(parsed)) {
    const validValue =
      typeof value === 'string' || typeof value === 'number' || typeof value === 'boolean';
    if (!/^[a-z][a-z0-9_]{0,63}$/.test(key) || !validValue) {
      return null;
    }
    result[key] = value;
  }
  return result;
}

/**
 * /ai/knowledge — SandAI 知识库集合查看与在线检索调试。
 * 集合列表按 scope 走服务端过滤，关键词在当前结果内做标题/名称/引擎匹配。
 */
export function KnowledgePage() {
  const { t } = useTranslation('knowledge');
  const queryClient = useQueryClient();
  const canSearch = useCan('ai:knowledge:search');
  const canIngest = useCan('ai:knowledge-document:create');

  const [scope, setScope] = useState('');
  const [keyword, setKeyword] = useState('');

  const allCollectionsQuery = useQuery({
    queryKey: ['v1', 'ai-knowledge-collections', 'all'],
    queryFn: () => listKnowledgeCollections(),
  });
  const collectionsQuery = useQuery({
    queryKey: ['v1', 'ai-knowledge-collections', scope || 'all'],
    queryFn: () => listKnowledgeCollections(scope || undefined),
  });
  const providersQuery = useQuery({
    queryKey: ['ai', 'provider-options'],
    queryFn: listAiProviderOptions,
    retry: 1,
  });

  const collections = useMemo(() => collectionsQuery.data?.items ?? [], [collectionsQuery.data]);
  const scopeSource = allCollectionsQuery.data?.items ?? collections;
  const scopeOptions = useMemo(
    () => Array.from(new Set(scopeSource.map((item) => item.scope))).sort(),
    [scopeSource],
  );
  const filteredCollections = useMemo(() => {
    const text = keyword.trim().toLowerCase();
    if (text === '') {
      return collections;
    }
    return collections.filter((item) =>
      [item.title, item.name, item.scope, item.engine].some((value) =>
        value.toLowerCase().includes(text),
      ),
    );
  }, [collections, keyword]);

  const [searchScope, setSearchScope] = useState('');
  const [queryText, setQueryText] = useState('');
  const [limit, setLimit] = useState(5);
  const [filtersText, setFiltersText] = useState('');
  const [formError, setFormError] = useState<string | null>(null);

  const search = useMutation({
    mutationFn: searchKnowledge,
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'ai-knowledge-collections'] });
  };

  const handleDebugScope = (nextScope: string) => {
    setSearchScope(nextScope);
    document.getElementById('knowledge-search-panel')?.scrollIntoView({ behavior: 'smooth' });
  };

  const handleSearch = () => {
    const text = queryText.trim();
    if (searchScope === '') {
      setFormError(t('searchPanel.errors.scopeRequired'));
      return;
    }
    if (text === '') {
      setFormError(t('searchPanel.errors.queryRequired'));
      return;
    }
    const filters = parseFilters(filtersText);
    if (filters === null) {
      setFormError(t('searchPanel.errors.filtersInvalid'));
      return;
    }
    setFormError(null);
    search.mutate({ scope: searchScope, query: text, limit, filters });
  };

  const collectionColumns: ColumnProps<KnowledgeCollection>[] = [
    {
      title: t('collections.columns.title'),
      dataIndex: 'title',
      render: (_value, item) => (
        <div className="flex flex-col">
          <Typography.Text strong>{item.title}</Typography.Text>
          <Typography.Text type="tertiary" size="small">
            {item.name}
          </Typography.Text>
        </div>
      ),
    },
    {
      title: t('collections.columns.scope'),
      dataIndex: 'scope',
      render: (value) => <Typography.Text code>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('collections.columns.engine'),
      dataIndex: 'engine',
      render: (value) => <Tag color="blue">{String(value ?? '')}</Tag>,
    },
    {
      title: t('collections.columns.status'),
      dataIndex: 'status',
      render: (value) =>
        Number(value) === 1 ? (
          <Tag color="green">{t('collections.status.enabled')}</Tag>
        ) : (
          <Tag color="red">{t('collections.status.disabled')}</Tag>
        ),
    },
    {
      title: t('collections.columns.documentCount'),
      dataIndex: 'document_count',
      render: (value) => String(value ?? 0),
    },
    {
      title: t('collections.columns.chunkCount'),
      dataIndex: 'chunk_count',
      render: (value) => String(value ?? 0),
    },
    {
      title: t('collections.columns.actions'),
      dataIndex: 'actions',
      render: (_value, item) => (
        <Button size="small" theme="borderless" onClick={() => handleDebugScope(item.scope)}>
          {t('collections.actions.debug')}
        </Button>
      ),
    },
  ];

  const searchedQuery = search.variables?.query ?? queryText;
  const hitColumns: ColumnProps<KnowledgeHit>[] = [
    { title: t('searchPanel.columns.index'), dataIndex: 'index', width: 70 },
    {
      title: t('searchPanel.columns.title'),
      dataIndex: 'title',
      render: (value) => <Typography.Text strong>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('searchPanel.columns.score'),
      dataIndex: 'score',
      width: 100,
      render: (value) => Number(value ?? 0).toFixed(4),
    },
    {
      title: t('searchPanel.columns.sourceUri'),
      dataIndex: 'source_uri',
      render: (value) => <Typography.Text code>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('searchPanel.columns.snippet'),
      dataIndex: 'snippet',
      render: (value) => (
        <Typography.Paragraph style={{ margin: 0 }}>{highlightKeywords(String(value ?? ''), searchedQuery)}</Typography.Paragraph>
      ),
    },
  ];

  const hasCollectionFilter = scope !== '' || keyword.trim() !== '';
  const showProviderOnboarding = providersQuery.isSuccess && (providersQuery.data?.items.length ?? 0) === 0;

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <Button icon={<IconRefresh />} loading={collectionsQuery.isFetching} onClick={refresh}>
            {t('actions.refresh')}
          </Button>
        }
      />

      {showProviderOnboarding ? <AiProviderOnboarding /> : null}

      <Card title={t('collections.title')}>
        <div className="flex flex-col gap-4">
          <div className="flex flex-wrap items-center gap-3">
            <Select
              value={scope}
              placeholder={t('collections.filters.scopeAll')}
              style={{ width: 220 }}
              onChange={(value) => setScope(String(value ?? ''))}
              optionList={[
                { label: t('collections.filters.scopeAll'), value: '' },
                ...scopeOptions.map((item) => ({ label: item, value: item })),
              ]}
            />
            <Input
              value={keyword}
              placeholder={t('collections.filters.keywordPlaceholder')}
              style={{ width: 280 }}
              showClear
              onChange={setKeyword}
            />
          </div>

          {collectionsQuery.isPending ? (
            <Table columns={collectionColumns} dataSource={[]} loading pagination={false} />
          ) : collectionsQuery.isError && collections.length === 0 ? (
            <ErrorState
              kind="error"
              error={collectionsQuery.error}
              onRetry={refresh}
              showHome={false}
            />
          ) : (
            <Table
              columns={collectionColumns}
              dataSource={filteredCollections}
              rowKey="id"
              pagination={false}
              empty={
                <Empty
                  title={hasCollectionFilter ? t('collections.emptyFiltered') : t('collections.empty')}
                  description={
                    hasCollectionFilter
                      ? t('collections.emptyFilteredDesc')
                      : t('collections.emptyDesc')
                  }
                />
              }
            />
          )}
        </div>
      </Card>

      <KnowledgeDocumentPanel collections={collections} canIngest={canIngest} />

      <div id="knowledge-search-panel">
        <Card title={t('searchPanel.title')}>
          <div className="flex flex-col gap-4">
          <Typography.Text type="secondary">{t('searchPanel.description')}</Typography.Text>
          {!canSearch ? (
            <Banner type="warning" fullMode={false} description={t('searchPanel.noPermission')} closeIcon={null} />
          ) : null}

          <div className="flex flex-wrap items-end gap-3">
            <div className="flex flex-col gap-1">
              <Typography.Text strong>{t('searchPanel.fields.scope')}</Typography.Text>
              <Select
                value={searchScope}
                placeholder={t('searchPanel.fields.scopePlaceholder')}
                style={{ width: 220 }}
                disabled={!canSearch}
                onChange={(value) => setSearchScope(String(value ?? ''))}
                optionList={scopeOptions.map((item) => ({ label: item, value: item }))}
              />
            </div>
            <div className="flex min-w-72 flex-1 flex-col gap-1">
              <Typography.Text strong>{t('searchPanel.fields.query')}</Typography.Text>
              <Input
                value={queryText}
                placeholder={t('searchPanel.fields.queryPlaceholder')}
                disabled={!canSearch}
                showClear
                onChange={setQueryText}
                onEnterPress={handleSearch}
              />
            </div>
            <div className="flex flex-col gap-1">
              <Typography.Text strong>{t('searchPanel.fields.limit')}</Typography.Text>
              <Select
                value={limit}
                style={{ width: 110 }}
                disabled={!canSearch}
                onChange={(value) => setLimit(Number(value ?? 5))}
                optionList={LIMIT_OPTIONS.map((item) => ({ label: String(item), value: item }))}
              />
            </div>
            <Button
              type="primary"
              icon={<IconSearch />}
              loading={search.isPending}
              disabled={!canSearch}
              onClick={handleSearch}
            >
              {t('searchPanel.actions.search')}
            </Button>
          </div>

          <div className="flex flex-col gap-1">
            <Typography.Text strong>{t('searchPanel.fields.filters')}</Typography.Text>
            <TextArea
              value={filtersText}
              rows={3}
              placeholder={t('searchPanel.fields.filtersPlaceholder')}
              disabled={!canSearch}
              onChange={setFiltersText}
            />
            <Typography.Text type="tertiary" size="small">
              {t('searchPanel.filtersHelp')}
            </Typography.Text>
          </div>

          {formError ? <Typography.Text type="danger">{formError}</Typography.Text> : null}

          {search.isError ? (
            <AdminErrorNotice
              error={search.error}
              onRetry={handleSearch}
              fallback={
                <Typography.Text type="danger">
                  {adminErrorMessage(search.error, t('searchPanel.errors.searchFailed'))}
                </Typography.Text>
              }
            />
          ) : null}

          {search.isSuccess ? (
            <Table
              columns={hitColumns}
              dataSource={search.data.hits}
              rowKey={(record) => `${record?.document_id ?? 'doc'}-${record?.chunk_id ?? record?.index ?? 0}`}
              pagination={false}
              empty={<Empty title={t('searchPanel.empty')} description={t('searchPanel.emptyDesc')} />}
            />
          ) : (
            <Empty title={t('searchPanel.initial')} description={t('searchPanel.initialDesc')} />
          )}
          </div>
        </Card>
      </div>
    </div>
  );
}
