import { useMemo } from 'react';

import { Button, Table, Typography } from '@douyinfe/semi-ui';
import { IconRefresh } from '@douyinfe/semi-icons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listOnlineUsers, type OnlineUser } from '@/api/v1/onlineUsers';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { isAdminForbidden } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';

/** 在线用户只读列表；会话吊销属于高危写，接口未开放前页面不提供假动作。 */
export function OnlineUsersPage() {
  const { t } = useTranslation('securityLogs');
  const queryClient = useQueryClient();

  const listQuery = useQuery({
    queryKey: ['v1', 'online-users'],
    queryFn: listOnlineUsers,
  });
  const users = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'online-users'] });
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
          kind={isAdminForbidden(listQuery.error) ? '403' : 'error'}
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
