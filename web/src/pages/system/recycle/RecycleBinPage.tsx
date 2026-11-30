import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { Button, Table, Tag, Toast, Typography } from '@douyinfe/semi-ui';

import { listRecycleItems, purgeRecycleItem, restoreRecycleItem, type RecycleItem } from '@/api/v1/recycle';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { confirmAction, confirmDanger } from '@/lib/confirmAction';
import { adminErrorMessage } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';

const QUERY_KEY = ['v1', 'recycle-items'] as const;

function itemName(item: RecycleItem): string {
  if (item.kind === 'dept') return item.dept.name;
  if (item.kind === 'post') return item.post.name;
  if (item.kind === 'dict_type') return item.dict_type.name;
  return item.dict_item.label;
}

export function RecycleBinPage() {
  const { t } = useTranslation('recycle');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: QUERY_KEY, queryFn: listRecycleItems });

  const restore = useMutation({
    mutationFn: restoreRecycleItem,
    onSuccess: async () => {
      Toast.success(t('restored'));
      await Promise.all([
        queryClient.invalidateQueries({ queryKey: QUERY_KEY }),
        queryClient.invalidateQueries(),
      ]);
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('actionFailed'))),
  });

  const purge = useMutation({
    mutationFn: purgeRecycleItem,
    onSuccess: async () => {
      Toast.success(t('purged'));
      await queryClient.invalidateQueries({ queryKey: QUERY_KEY });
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

  if (query.isError || query.isPaused) {
    return (
      <div className="flex flex-col gap-4">
        <PageHeader title={t('title')} subtitle={t('subtitle')} />
        <ErrorState kind="error" error={query.error} paused={query.isPaused} onRetry={() => void query.refetch()} showHome={false} />
      </div>
    );
  }

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('title')} subtitle={t('subtitle')} />
      <Table
        rowKey="id"
        loading={query.isPending}
        dataSource={query.data?.items ?? []}
        pagination={false}
        empty={<Empty title={t('empty')} description={t('emptyDesc')}><Button onClick={() => navigate('/system/dept')}>{t('backToDepts')}</Button></Empty>}
        columns={[
          {
            title: t('columns.type'),
            dataIndex: 'kind',
            width: 120,
            render: (kind: RecycleItem['kind']) => <Tag>{t(`kinds.${kind === 'dict_type' ? 'dictType' : kind === 'dict_item' ? 'dictItem' : kind}`)}</Tag>,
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
    </div>
  );
}
