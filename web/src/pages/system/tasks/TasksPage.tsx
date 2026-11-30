import { useMemo, useState } from 'react';

import { Button, Card, Skeleton, Table, Tag, Typography } from '@douyinfe/semi-ui';
import { IconEyeOpened, IconRefresh } from '@douyinfe/semi-icons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listSchedules, type Schedule } from '@/api/v1/schedules';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { formatDateTime } from '@/lib/format';
import { ScheduleRunsDrawer } from './ScheduleRunsDrawer';

const QUERY_KEY = ['v1', 'schedules'] as const;

function LastResultCell({ schedule }: { schedule: Schedule }) {
  const { t } = useTranslation('tasks');
  if (schedule.last_run_succeeded === null || schedule.last_run_time === null) {
    return <Typography.Text type="tertiary">{t('lastResult.none')}</Typography.Text>;
  }
  return (
    <div className="flex flex-col gap-1">
      <Tag color={schedule.last_run_succeeded ? 'green' : 'red'}>
        {schedule.last_run_succeeded ? t('lastResult.succeeded') : t('lastResult.failed')}
      </Tag>
      <Typography.Text type="secondary" size="small">
        {formatDateTime(schedule.last_run_time)}
      </Typography.Text>
    </div>
  );
}

/**
 * /system/tasks — 定时任务只读查看页：看执行周期、上次结果和执行记录。
 * 契约明确网页不做启停、立即执行与死信重放，本页因此没有任何写入口。
 */
export function TasksPage() {
  const { t } = useTranslation('tasks');
  const queryClient = useQueryClient();

  const listQuery = useQuery({ queryKey: QUERY_KEY, queryFn: listSchedules });
  const schedules = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);

  const [current, setCurrent] = useState<Schedule | null>(null);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: QUERY_KEY });
  };

  const columns: ColumnProps<Schedule>[] = [
    {
      title: t('columns.name'),
      dataIndex: 'name',
      render: (_value, schedule) => (
        <div className="flex flex-col">
          <Typography.Text strong>{schedule.name}</Typography.Text>
          {schedule.description ? (
            <Typography.Text type="secondary" size="small">
              {schedule.description}
            </Typography.Text>
          ) : null}
        </div>
      ),
    },
    {
      title: t('columns.schedule'),
      dataIndex: 'schedule_text',
      width: 140,
      render: (value) => String(value ?? ''),
    },
    {
      title: t('columns.lastResult'),
      dataIndex: 'last_run_succeeded',
      width: 170,
      render: (_value, schedule) => <LastResultCell schedule={schedule} />,
    },
    {
      title: t('columns.status'),
      dataIndex: 'status',
      width: 110,
      render: (value) => {
        const status = String(value ?? '') as Schedule['status'];
        return (
          <Tag color={status === 'enabled' ? 'green' : 'grey'}>
            {t(`statusLabels.${status}`)}
          </Tag>
        );
      },
    },
    {
      title: t('columns.actions'),
      dataIndex: 'actions',
      width: 130,
      render: (_value, schedule) => (
        <Button
          size="small"
          theme="borderless"
          icon={<IconEyeOpened />}
          onClick={() => setCurrent(schedule)}
        >
          {t('actions.runs')}
        </Button>
      ),
    },
  ];

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <Button
            icon={<IconRefresh />}
            loading={listQuery.isFetching}
            onClick={refresh}
          >
            {t('actions.refresh')}
          </Button>
        }
      />

      {listQuery.isError || listQuery.isPaused ? (
        <ErrorState
          kind="error"
          error={listQuery.error}
          paused={listQuery.isPaused}
          onRetry={() => void listQuery.refetch()}
          showHome={false}
        />
      ) : listQuery.isPending ? (
        <Card>
          <Skeleton placeholder={<Skeleton.Paragraph rows={5} />} loading />
        </Card>
      ) : schedules.length === 0 ? (
        <Empty title={t('empty')} description={t('emptyDesc')} />
      ) : (
        <Table
          columns={columns}
          dataSource={schedules}
          rowKey="code"
          pagination={false}
        />
      )}

      <ScheduleRunsDrawer schedule={current} onClose={() => setCurrent(null)} />
    </div>
  );
}
