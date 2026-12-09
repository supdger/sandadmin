import { useMemo, useState } from 'react';

import { Button, Card, Skeleton, Table, Tag, Typography } from '@douyinfe/semi-ui';
import { IconEyeOpened } from '@douyinfe/semi-icons';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listSchedules, type Schedule } from '@/api/v1/schedules';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { isAdminForbidden } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { ScheduleRunsDrawer } from './ScheduleRunsDrawer';

const QUERY_KEY = ['v1', 'schedules'] as const;

function LastResultCell({ schedule }: { schedule: Schedule }) {
  const { t } = useTranslation('tasks');
  if (schedule.last_run_succeeded === null || schedule.last_run_time === null) {
    return <Typography.Text type="tertiary">{t('schedules.lastResult.none')}</Typography.Text>;
  }
  return (
    <div className="flex flex-col gap-1">
      <Tag color={schedule.last_run_succeeded ? 'green' : 'red'}>
        {schedule.last_run_succeeded ? t('schedules.lastResult.succeeded') : t('schedules.lastResult.failed')}
      </Tag>
      <Typography.Text type="secondary" size="small">
        {formatDateTime(schedule.last_run_time)}
      </Typography.Text>
    </div>
  );
}

/** 定时任务只读列表；启停和立即执行是高危写，本页不提供入口。 */
export function SchedulesPanel() {
  const { t } = useTranslation('tasks');
  const listQuery = useQuery({ queryKey: QUERY_KEY, queryFn: listSchedules });
  const schedules = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);
  const [current, setCurrent] = useState<Schedule | null>(null);

  const columns: ColumnProps<Schedule>[] = [
    {
      title: t('schedules.columns.name'),
      dataIndex: 'name',
      render: (_value, schedule) => (
        <div className="flex min-w-0 flex-col">
          <Typography.Text strong>{schedule.name}</Typography.Text>
          {schedule.description ? (
            <Typography.Text type="secondary" size="small" ellipsis={{ showTooltip: true }}>
              {schedule.description}
            </Typography.Text>
          ) : null}
        </div>
      ),
    },
    {
      title: t('schedules.columns.schedule'),
      dataIndex: 'schedule_text',
      width: 150,
      render: (value) => String(value ?? ''),
    },
    {
      title: t('schedules.columns.lastResult'),
      dataIndex: 'last_run_succeeded',
      width: 170,
      render: (_value, schedule) => <LastResultCell schedule={schedule} />,
    },
    {
      title: t('schedules.columns.status'),
      dataIndex: 'status',
      width: 110,
      render: (value) => {
        const status = String(value ?? '') as Schedule['status'];
        return (
          <Tag color={status === 'enabled' ? 'green' : 'grey'}>
            {t(`schedules.statusLabels.${status}`)}
          </Tag>
        );
      },
    },
    {
      title: t('schedules.columns.actions'),
      dataIndex: 'actions',
      width: 130,
      render: (_value, schedule) => (
        <Button
          size="small"
          theme="borderless"
          icon={<IconEyeOpened />}
          onClick={() => setCurrent(schedule)}
        >
          {t('schedules.actions.runs')}
        </Button>
      ),
    },
  ];

  if (listQuery.isError || listQuery.isPaused) {
    return (
      <ErrorState
        kind={isAdminForbidden(listQuery.error) ? '403' : 'error'}
        error={listQuery.error}
        paused={listQuery.isPaused}
        onRetry={() => void listQuery.refetch()}
        showHome={false}
      />
    );
  }
  if (listQuery.isPending) {
    return (
      <Card>
        <Skeleton placeholder={<Skeleton.Paragraph rows={5} />} loading />
      </Card>
    );
  }

  return (
    <>
      <Typography.Text type="secondary">{t('schedules.subtitle')}</Typography.Text>
      {schedules.length === 0 ? (
        <Empty title={t('schedules.empty')} description={t('schedules.emptyDesc')} />
      ) : (
        <Table columns={columns} dataSource={schedules} rowKey="code" pagination={false} />
      )}
      <ScheduleRunsDrawer schedule={current} onClose={() => setCurrent(null)} />
    </>
  );
}
