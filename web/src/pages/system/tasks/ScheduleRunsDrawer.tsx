import { Descriptions, SideSheet, Skeleton, Tag, Typography } from '@douyinfe/semi-ui';
import { IconClose } from '@douyinfe/semi-icons';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { listScheduleRuns, type Schedule, type ScheduleRun } from '@/api/v1/schedules';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { formatDateTime } from '@/lib/format';
import { TaskStateTag } from './TaskStateTag';

export interface ScheduleRunsDrawerProps {
  /** null 表示抽屉关闭；打开期间按 code 拉执行记录。 */
  schedule: Schedule | null;
  onClose: () => void;
}

function RunRow({ run }: { run: ScheduleRun }) {
  const { t } = useTranslation('tasks');
  return (
    <div
      className="flex flex-col gap-1 pb-3"
      style={{ borderBottom: '1px solid var(--semi-color-border)' }}
    >
      <div className="flex items-center gap-2">
        <Typography.Text strong>{formatDateTime(run.start_time)}</Typography.Text>
        <TaskStateTag state={run.state} />
      </div>
      <Typography.Text type="secondary" size="small">
        {t('runs.finishTime')}：{run.finish_time ? formatDateTime(run.finish_time) : '—'}
      </Typography.Text>
      <Typography.Text>{run.stage_text}</Typography.Text>
      {run.error_text ? (
        <Typography.Text type="danger">
          {t('runs.error')}：{run.error_text}
        </Typography.Text>
      ) : null}
    </div>
  );
}

/** 定时任务执行记录抽屉：按时间倒序白话列出每次执行到哪一步、失败卡在哪。 */
export function ScheduleRunsDrawer({ schedule, onClose }: ScheduleRunsDrawerProps) {
  const { t } = useTranslation('tasks');

  const runsQuery = useQuery({
    queryKey: ['v1', 'schedules', 'runs', schedule?.code],
    queryFn: () => listScheduleRuns(schedule?.code ?? ''),
    enabled: schedule !== null,
  });
  const runs = runsQuery.data?.items ?? [];

  return (
    <SideSheet
      visible={schedule !== null}
      width={560}
      title={schedule ? `${schedule.name} · ${t('runs.title')}` : t('runs.title')}
      onCancel={onClose}
      motion={false}
      closeOnEsc
      // 默认关闭图标的可读名称是英文 close，换成中文「关闭」让读屏和验收能识别。
      closeIcon={<IconClose aria-label={t('runs.close')} />}
    >
      {schedule === null ? null : (
        <div className="flex flex-col gap-4">
          <Descriptions align="left" size="small">
            <Descriptions.Item itemKey={t('runs.schedule')}>
              {schedule.schedule_text}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('runs.status')}>
              <Tag color={schedule.status === 'enabled' ? 'green' : 'grey'}>
                {t(`statusLabels.${schedule.status}`)}
              </Tag>
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('runs.source')}>
              {schedule.source_label ?? '—'}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('runs.nextRunTime')}>
              {schedule.next_run_time ? formatDateTime(schedule.next_run_time) : '—'}
            </Descriptions.Item>
          </Descriptions>
          {runsQuery.isPending ? (
            <Skeleton placeholder={<Skeleton.Paragraph rows={6} />} loading />
          ) : runsQuery.isError ? (
            <ErrorState
              kind="error"
              error={runsQuery.error}
              onRetry={() => void runsQuery.refetch()}
              showHome={false}
            />
          ) : runs.length === 0 ? (
            <Empty title={t('runs.empty')} description={t('runs.emptyDesc')} />
          ) : (
            <div className="flex flex-col gap-3">
              {runs.map((item) => (
                <RunRow key={item.id} run={item} />
              ))}
            </div>
          )}
        </div>
      )}
    </SideSheet>
  );
}
