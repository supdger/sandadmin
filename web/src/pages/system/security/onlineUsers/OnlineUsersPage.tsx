import { useMemo } from 'react';

import { Button, Table, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { IconExit, IconRefresh } from '@douyinfe/semi-icons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listOnlineUsers, type OnlineUser } from '@/api/v1/onlineUsers';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { confirmDanger } from '@/lib/confirmAction';
import { formatDateTime } from '@/lib/format';
import { useUrlQuery, type UrlQueryFields } from '@/hooks/useUrlQuery';

const URL_FIELDS: UrlQueryFields = {
  offline_ids: {},
};

export function OnlineUsersPage() {
  const { t } = useTranslation('securityLogs');
  const queryClient = useQueryClient();
  const { values, setValues } = useUrlQuery(URL_FIELDS);
  const offlineIds = useMemo(() => {
    const joined = (values.offline_ids as string | undefined) ?? '';
    return joined.split(',').filter(Boolean);
  }, [values.offline_ids]);

  const listQuery = useQuery({
    queryKey: ['v1', 'online-users'],
    queryFn: listOnlineUsers,
  });
  const users = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'online-users'] });
  };

  const markOffline = (item: OnlineUser) => {
    confirmDanger({
      title: t('online.confirm.title', { name: item.nickname }),
      content: t('online.confirm.content'),
      okText: t('online.confirm.ok'),
      cancelText: t('online.confirm.cancel'),
      closable: false,
      okButtonProps: { 'aria-label': t('online.confirm.ok') },
      cancelButtonProps: { 'aria-label': t('online.confirm.cancel') },
      onOk: () => {
        if (!offlineIds.includes(item.id)) {
          setValues({ offline_ids: [...offlineIds, item.id].join(',') });
        }
        Toast.success(t('online.offlineDone', { name: item.nickname }));
      },
    });
  };

  const columns: ColumnProps<OnlineUser>[] = [
    {
      title: t('online.columns.nickname'),
      dataIndex: 'nickname',
      width: 140,
      render: (value) => <Typography.Text strong>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('online.columns.enterTime'),
      dataIndex: 'create_time',
      width: 160,
      render: (value) => formatDateTime(String(value ?? '')),
    },
    {
      title: t('online.columns.location'),
      dataIndex: 'location',
      width: 140,
    },
    {
      title: t('online.columns.deviceType'),
      dataIndex: 'device_type',
      width: 120,
      render: (value) => t(`online.devices.${String(value ?? 'computer')}`),
    },
    {
      title: t('online.columns.state'),
      dataIndex: 'state',
      width: 110,
      render: (_value, item) =>
        offlineIds.includes(item.id) ? (
          <Tag color="grey">{t('online.states.offline')}</Tag>
        ) : (
          <Tag color="green">{t('online.states.online')}</Tag>
        ),
    },
    {
      title: t('online.columns.actions'),
      dataIndex: 'actions',
      width: 130,
      render: (_value, item) => (
        <Button
          size="small"
          theme="borderless"
          type="danger"
          icon={<IconExit />}
          disabled={offlineIds.includes(item.id)}
          onClick={() => markOffline(item)}
        >
          {t('online.actions.forceOffline')}
        </Button>
      ),
    },
  ];

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('online.title')}
        subtitle={t('online.subtitle')}
        extra={
          <Button icon={<IconRefresh />} loading={listQuery.isFetching} onClick={refresh}>
            {t('online.actions.refresh')}
          </Button>
        }
      />

      {listQuery.isPending ? (
        <Table columns={columns} dataSource={[]} loading pagination={false} />
      ) : listQuery.isError || listQuery.isPaused ? (
        <ErrorState
          kind="error"
          error={listQuery.error}
          paused={listQuery.isPaused}
          onRetry={() => void listQuery.refetch()}
          showHome={false}
        />
      ) : (
        <Table
          columns={columns}
          dataSource={users}
          rowKey="id"
          pagination={false}
          empty={<Empty title={t('online.empty')} description={t('online.emptyDesc')} />}
        />
      )}
    </div>
  );
}
