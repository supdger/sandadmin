import { useEffect, useRef, useState } from 'react';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button, Input, Select, Table, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { IconSearch } from '@douyinfe/semi-icons';

import { listRecycleItems, purgeRecycleItem, restoreRecycleItem, type RecycleItem } from '@/api/v1/recycle';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { ListPagination } from '@/components/ListPagination';
import { PageHeader } from '@/components/PageHeader';
import { useDefaultPageSize } from '@/hooks/useDefaultPageSize';
import { useUrlQuery, type UrlQueryFields } from '@/hooks/useUrlQuery';
import { confirmAction, confirmDanger } from '@/lib/confirmAction';
import { adminErrorMessage } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { PATH_DATA_DICT, PATH_SYSTEM_DEPT, PATH_SYSTEM_POST } from '@/routes/paths';

const URL_FIELDS: UrlQueryFields = {
  keyword: {},
  kind: {},
  page: { kind: 'number', defaultValue: 1 },
  page_size: { kind: 'number' },
};

function itemName(item: RecycleItem): string {
  if (item.kind === 'dept') return item.dept.name;
  if (item.kind === 'post') return item.post.name;
  if (item.kind === 'dict_type') return item.dict_type.name;
  return item.dict_item.label;
}

function kindLabelKey(kind: RecycleItem['kind']): 'dept' | 'post' | 'dictType' | 'dictItem' {
  if (kind === 'dict_type') return 'dictType';
  if (kind === 'dict_item') return 'dictItem';
  return kind;
}

export function RecycleBinPage() {
  const { t } = useTranslation('recycle');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const { values, setValues } = useUrlQuery(URL_FIELDS);

  const keyword = (values.keyword as string | undefined) ?? '';
  const kind = values.kind as RecycleItem['kind'] | undefined;
  const page = (values.page as number | undefined) ?? 1;
  const defaultPageSize = useDefaultPageSize();
  const pageSize = (values.page_size as number | undefined) ?? defaultPageSize;

  const [keywordInput, setKeywordInput] = useState(keyword);
  const lastPushed = useRef(keyword);
  useEffect(() => {
    if (keyword !== lastPushed.current) {
      lastPushed.current = keyword;
      setKeywordInput(keyword);
    }
  }, [keyword]);
  useEffect(() => {
    const timer = window.setTimeout(() => {
      const next = keywordInput.trim();
      if (next !== keyword) {
        lastPushed.current = next;
        setValues({ keyword: next || undefined, page: 1 });
      }
    }, 300);
    return () => window.clearTimeout(timer);
  }, [keywordInput, keyword, setValues]);

  const queryKey = ['v1', 'recycle-items', { keyword, kind, page, page_size: pageSize }] as const;
  const query = useQuery({
    queryKey,
    queryFn: () => listRecycleItems({ keyword: keyword || undefined, kind, page, page_size: pageSize }),
  });

  const hasFilter = Boolean(keyword || kind);
  const clearFilters = () => {
    lastPushed.current = '';
    setKeywordInput('');
    setValues({ keyword: undefined, kind: undefined, page: 1 });
  };

  const restore = useMutation({
    mutationFn: restoreRecycleItem,
    onSuccess: async () => {
      Toast.success(t('restored'));
      await queryClient.invalidateQueries();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('actionFailed'))),
  });

  const purge = useMutation({
    mutationFn: purgeRecycleItem,
    onSuccess: async () => {
      Toast.success(t('purged'));
      await queryClient.invalidateQueries({ queryKey: ['v1', 'recycle-items'] });
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('actionFailed'))),
  });

  const askRestore = (item: RecycleItem) => {
    confirmAction({
      title: t('restoreConfirmTitle'),
      content: t('restoreConfirmContent', { name: itemName(item) }),
      okText: t('restore'),
      cancelText: t('cancel'),
      onOk: () => restore.mutateAsync(item.id),
    });
  };

  const askPurge = (item: RecycleItem) => {
    confirmDanger({
      title: t('purgedConfirmTitle'),
      content: t('purgedConfirmContent', { name: itemName(item) }),
      okText: t('confirmDelete'),
      cancelText: t('cancel'),
      okButtonProps: { type: 'danger', theme: 'solid' },
      onOk: () => purge.mutateAsync(item.id),
    });
  };

  const emptyState = hasFilter ? (
    <Empty title={t('noResult')} description={t('noResultDesc')}>
      <Button onClick={clearFilters}>{t('filters.clear')}</Button>
    </Empty>
  ) : (
    <Empty title={t('empty')} description={t('emptyDesc')}>
      <div className="flex flex-wrap justify-center gap-2">
        <Button onClick={() => navigate(PATH_SYSTEM_DEPT)}>{t('backToDepts')}</Button>
        <Button onClick={() => navigate(PATH_SYSTEM_POST)}>{t('backToPosts')}</Button>
        <Button onClick={() => navigate(PATH_DATA_DICT)}>{t('backToDicts')}</Button>
      </div>
    </Empty>
  );

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('title')} subtitle={t('subtitle')} />

      <div className="flex flex-wrap items-center gap-2">
        <Input
          prefix={<IconSearch />}
          placeholder={t('filters.keywordPlaceholder')}
          value={keywordInput}
          onChange={setKeywordInput}
          showClear
          size="small"
          style={{ width: 220 }}
        />
        <Select
          placeholder={t('filters.typePlaceholder')}
          value={kind}
          showClear
          size="small"
          style={{ width: 150 }}
          onChange={(value) => setValues({ kind: (value as RecycleItem['kind']) || undefined, page: 1 })}
          optionList={[
            { value: 'dept', label: t('kinds.dept') },
            { value: 'post', label: t('kinds.post') },
            { value: 'dict_type', label: t('kinds.dictType') },
            { value: 'dict_item', label: t('kinds.dictItem') },
          ]}
        />
        <Button type="tertiary" size="small" onClick={() => void query.refetch()}>
          {t('common:actions.refresh')}
        </Button>
        {hasFilter ? (
          <Button type="tertiary" size="small" onClick={clearFilters}>
            {t('filters.clear')}
          </Button>
        ) : null}
      </div>

      {query.isError || query.isPaused ? (
        <ErrorState kind="error" error={query.error} paused={query.isPaused} onRetry={() => void query.refetch()} showHome={false} />
      ) : (
        <>
          <Table
            rowKey="id"
            loading={query.isPending || (query.isFetching && !query.data)}
            dataSource={query.data?.items ?? []}
            pagination={false}
            empty={emptyState}
            columns={[
              {
                title: t('columns.type'),
                dataIndex: 'kind',
                width: 120,
                render: (value: RecycleItem['kind']) => <Tag>{t(`kinds.${kindLabelKey(value)}`)}</Tag>,
              },
              {
                title: t('columns.name'),
                width: 260,
                render: (_, item) => <Typography.Text ellipsis={{ showTooltip: true }}>{itemName(item)}</Typography.Text>,
              },
              {
                title: t('columns.deleteTime'),
                dataIndex: 'delete_time',
                width: 190,
                render: (value: string) => formatDateTime(value),
              },
              {
                title: t('columns.actions'),
                width: 190,
                render: (_, item) => (
                  <div className="flex items-center gap-2">
                    <Button type="primary" theme="borderless" size="small" onClick={() => askRestore(item)}>
                      {t('restore')}
                    </Button>
                    <Button type="danger" theme="borderless" size="small" onClick={() => askPurge(item)}>
                      {t('purge')}
                    </Button>
                  </div>
                ),
              },
            ]}
          />
          {(query.data?.total ?? 0) > 0 ? (
            <ListPagination
              total={query.data?.total ?? 0}
              page={page}
              pageSize={pageSize}
              onChange={(nextPage, nextSize) =>
                setValues({
                  page: nextPage,
                  page_size: nextSize === defaultPageSize ? undefined : nextSize,
                })
              }
            />
          ) : null}
        </>
      )}
    </div>
  );
}
