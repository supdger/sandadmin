import { Button, Card, Skeleton, Tag, Typography } from '@douyinfe/semi-ui';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';

import { opsApi } from '@/api/v1/ops';
import { getServiceMonitor, type ServiceState } from '@/api/v1/serviceMonitor';
import { useCan } from '@/hooks/useCan';
import { formatDateTime } from '@/lib/format';
import { isAdminForbidden } from '@/lib/adminError';
import { LoadError } from './LoadError';

const STATE_COLORS: Record<ServiceState, TagColor> = {
  normal: 'green',
  warning: 'yellow',
  danger: 'red',
};

const STATE_ORDER: Record<ServiceState, number> = {
  danger: 0,
  warning: 1,
  normal: 2,
};

function taskCount(total: number | undefined, loading: boolean): string {
  if (loading) return '…';
  return String(total ?? 0);
}

/** 工作台运行状态卡：服务健康与后台任务风险一屏看清，异常可直接进处理页。 */
export function SystemStatusPanel() {
  const { t } = useTranslation('workbench');
  const { t: ts } = useTranslation('serviceMonitor');
  const canMonitor = useCan('system:monitor:index');
  const canOpsTasks = useCan('ops:task:index');

  const services = useQuery({
    queryKey: ['dashboard', 'service-monitor'],
    queryFn: getServiceMonitor,
    enabled: canMonitor,
    refetchInterval: 60_000,
  });
  const runningTasks = useQuery({
    queryKey: ['dashboard', 'ops-task-count', 'running'],
    queryFn: () => opsApi.listTaskRuns({ state: 'running', page: 1, page_size: 1 }),
    enabled: canOpsTasks,
    refetchInterval: 15_000,
  });
  const failedTasks = useQuery({
    queryKey: ['dashboard', 'ops-task-count', 'failed'],
    queryFn: () => opsApi.listTaskRuns({ state: 'failed', page: 1, page_size: 1 }),
    enabled: canOpsTasks,
    refetchInterval: 15_000,
  });
  const deadTasks = useQuery({
    queryKey: ['dashboard', 'ops-task-count', 'dead'],
    queryFn: () => opsApi.listTaskRuns({ state: 'dead', page: 1, page_size: 1 }),
    enabled: canOpsTasks,
    refetchInterval: 15_000,
  });

  if (!canMonitor && !canOpsTasks) {
    return null;
  }

  const serviceItems = [...(services.data?.items ?? [])].sort(
    (a, b) => STATE_ORDER[a.state] - STATE_ORDER[b.state],
  );
  const worstState = serviceItems[0]?.state ?? 'normal';
  const tasksLoading = runningTasks.isPending || failedTasks.isPending || deadTasks.isPending;
  const deadTotal = deadTasks.data?.total ?? 0;
  const failedTotal = failedTasks.data?.total ?? 0;
  const taskUpdatedAt = Math.max(runningTasks.dataUpdatedAt, failedTasks.dataUpdatedAt, deadTasks.dataUpdatedAt);

  return (
    <Card
      title={t('systemStatus.title')}
      headerExtraContent={
        <div className="flex items-center gap-2">
          {canOpsTasks ? (
            <Link to="/ops/task-center">
              <Button size="small" theme="borderless">
                {t('systemStatus.openTasks')}
              </Button>
            </Link>
          ) : null}
          {canMonitor ? (
            <Link to="/system/monitor">
              <Button size="small" theme="borderless">
                {t('systemStatus.openMonitor')}
              </Button>
            </Link>
          ) : null}
        </div>
      }
    >
      <div className="grid grid-cols-1 gap-4 lg:grid-cols-2">
        {canMonitor ? (
          <div className="flex flex-col gap-3">
            <div className="flex items-center justify-between">
              <Typography.Text strong>{t('systemStatus.services')}</Typography.Text>
              {services.isPending ? null : (
                <Tag color={STATE_COLORS[worstState]}>{ts(`states.${worstState}`)}</Tag>
              )}
            </div>
            {services.isError || services.isPaused ? (
              isAdminForbidden(services.error) ? null : (
                <LoadError error={services.error} paused={services.isPaused} onRetry={() => void services.refetch()} />
              )
            ) : services.isPending ? (
              <Skeleton loading placeholder={<Skeleton.Paragraph rows={3} />}>
                <div />
              </Skeleton>
            ) : (
              <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                {serviceItems.map((item) => (
                  <div key={item.key} className="rounded-md border border-[var(--semi-color-border)] px-3 py-2">
                    <div className="flex items-center justify-between gap-2">
                      <Typography.Text size="small" strong>
                        {ts(`services.${item.key}`)}
                      </Typography.Text>
                      <Tag size="small" color={STATE_COLORS[item.state]}>
                        {ts(`states.${item.state}`)}
                      </Tag>
                    </div>
                    <Typography.Text type="secondary" size="small" ellipsis={{ rows: 1, showTooltip: true }}>
                      {item.summary}
                    </Typography.Text>
                  </div>
                ))}
              </div>
            )}
          </div>
        ) : null}

        {canOpsTasks ? (
          <div className="flex flex-col gap-3">
            <div className="flex items-center justify-between">
              <Typography.Text strong>{t('systemStatus.tasks')}</Typography.Text>
              {deadTotal > 0 ? (
                <Tag color="red">{t('systemStatus.needHandle')}</Tag>
              ) : failedTotal > 0 ? (
                <Tag color="yellow">{t('systemStatus.hasFailed')}</Tag>
              ) : (
                <Tag color="green">{t('systemStatus.healthy')}</Tag>
              )}
            </div>
            <div className="grid grid-cols-3 gap-2">
              <div className="rounded-md bg-[var(--semi-color-fill-0)] p-3">
                <Typography.Text type="secondary" size="small">{t('systemStatus.running')}</Typography.Text>
                <Typography.Title heading={4} style={{ margin: 0 }}>
                  {taskCount(runningTasks.data?.total, tasksLoading)}
                </Typography.Title>
              </div>
              <div className="rounded-md bg-[var(--semi-color-fill-0)] p-3">
                <Typography.Text type="secondary" size="small">{t('systemStatus.failed')}</Typography.Text>
                <Typography.Title heading={4} style={{ margin: 0 }}>
                  {taskCount(failedTasks.data?.total, tasksLoading)}
                </Typography.Title>
              </div>
              <div className="rounded-md bg-[var(--semi-color-fill-0)] p-3">
                <Typography.Text type="secondary" size="small">{t('systemStatus.dead')}</Typography.Text>
                <Typography.Title heading={4} style={{ margin: 0, color: deadTotal > 0 ? 'var(--semi-color-danger)' : undefined }}>
                  {taskCount(deadTasks.data?.total, tasksLoading)}
                </Typography.Title>
              </div>
            </div>
            {taskUpdatedAt > 0 ? (
              <Typography.Text type="tertiary" size="small">
                {t('systemStatus.updatedAt', { time: formatDateTime(new Date(taskUpdatedAt).toISOString()) })}
              </Typography.Text>
            ) : null}
          </div>
        ) : null}
      </div>
    </Card>
  );
}
