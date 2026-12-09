import { useState } from 'react';

import {
  Button,
  Card,
  Input,
  Pagination,
  Select,
  SideSheet,
  Table,
  Tabs,
  Tag,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { IconEyeOpened, IconRefresh, IconRedo } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { opsApi, type OpsSchedule, type OpsTaskRun } from '@/api/v1/ops';
import type { TaskState } from '@/api/v1/types';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { formatDateTime } from '@/lib/format';

const PAGE_SIZE = 20;
const STATE_OPTIONS: Array<TaskState | 'dead'> = ['queued', 'running', 'succeeded', 'failed', 'cancelled', 'dead'];

function stateColor(state: TaskState): 'green' | 'blue' | 'red' | 'grey' | 'orange' {
  if (state === 'succeeded') return 'green';
  if (state === 'running') return 'blue';
  if (state === 'failed') return 'red';
  if (state === 'queued') return 'orange';
  return 'grey';
}

function timeText(value: unknown): string {
  return value ? formatDateTime(String(value)) : '—';
}

/** 异步任务队列与定时调度监控：状态筛选、日志查看、死信一键重试。 */
export function TaskOpsPage() {
  const { t } = useTranslation('ops');
  const queryClient = useQueryClient();
  const canRetry = useCan('ops:task:retry');
  const [tab, setTab] = useState('tasks');
  const [state, setState] = useState<TaskState | 'dead' | ''>('');
  const [type, setType] = useState('');
  const [page, setPage] = useState(1);
  const [schedulePage, setSchedulePage] = useState(1);
  const [logTask, setLogTask] = useState<OpsTaskRun | null>(null);

  const tasksQuery = useQuery({
    queryKey: ['ops', 'task-runs', { state, type, page }],
    queryFn: () =>
      opsApi.listTaskRuns({
        state: state || undefined,
        type: type || undefined,
        page,
        page_size: PAGE_SIZE,
      }),
    placeholderData: (previous) => previous,
    refetchInterval: (query) =>
      (query.state.data?.items ?? []).some((item) => item.state === 'queued' || item.state === 'running') ? 3_000 : false,
  });

  const schedulesQuery = useQuery({
    queryKey: ['ops', 'schedules', schedulePage],
    queryFn: () => opsApi.listSchedules({ page: schedulePage, page_size: PAGE_SIZE }),
    enabled: tab === 'schedules',
  });

  const logsQuery = useQuery({
    queryKey: ['ops', 'task-logs', logTask?.id],
    queryFn: () => opsApi.listTaskLogs(logTask?.id ?? ''),
    enabled: logTask !== null,
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['ops', 'task-runs'] });
    void queryClient.invalidateQueries({ queryKey: ['ops', 'schedules'] });
  };

  const retry = useMutation({
    mutationFn: (taskId: string) => opsApi.retryDeadTask(taskId),
    onSuccess: () => {
      Toast.success(t('taskCenter.retrySuccess'));
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('taskCenter.retryFailed'))),
  });

  const confirmRetry = (item: OpsTaskRun) => {
    confirmDanger({
      title: t('taskCenter.retryConfirmTitle'),
      content: t('taskCenter.retryConfirmContent'),
      okText: t('taskCenter.retry'),
      cancelText: t('transfer.cancel'),
      onOk: () => retry.mutate(item.id),
    });
  };

  const taskColumns: ColumnProps<OpsTaskRun>[] = [
    {
      title: t('taskCenter.columns.type'),
      dataIndex: 'type',
      render: (value) => <Typography.Text code>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('taskCenter.columns.state'),
      dataIndex: 'state',
      render: (value, item) => (
        <span className="flex items-center gap-1">
          <Tag color={stateColor(item.state)}>{t(`taskCenter.states.${String(value ?? '')}`)}</Tag>
          {item.dead_letter_time ? <Tag color="red">{t('taskCenter.states.dead')}</Tag> : null}
        </span>
      ),
    },
    {
      title: t('taskCenter.columns.progress'),
      dataIndex: 'progress',
      render: (value) => (value === null || value === undefined ? '—' : `${Number(value)}%`),
    },
    {
      title: t('taskCenter.columns.attempt'),
      dataIndex: 'attempt',
      render: (_value, item) => `${item.attempt}/${item.max_attempts}`,
    },
    {
      title: t('taskCenter.columns.availableTime'),
      dataIndex: 'available_time',
      render: timeText,
    },
    {
      title: t('taskCenter.columns.deadLetterTime'),
      dataIndex: 'dead_letter_time',
      render: timeText,
    },
    {
      title: t('taskCenter.columns.error'),
      dataIndex: 'error_message',
      render: (value) => (
        <Typography.Text type="danger" ellipsis={{ rows: 1, showTooltip: true }}>
          {value ? String(value) : '—'}
        </Typography.Text>
      ),
    },
    {
      title: t('taskCenter.columns.actions'),
      dataIndex: 'actions',
      render: (_value, item) => (
        <span className="flex items-center gap-1">
          <Button size="small" theme="borderless" icon={<IconEyeOpened />} onClick={() => setLogTask(item)}>
            {t('taskCenter.logs')}
          </Button>
          {item.dead_letter_time ? (
            <Button
              size="small"
              theme="borderless"
              type="warning"
              icon={<IconRedo />}
              disabled={!canRetry}
              loading={retry.isPending && retry.variables === item.id}
              onClick={() => confirmRetry(item)}
            >
              {t('taskCenter.retry')}
            </Button>
          ) : null}
        </span>
      ),
    },
  ];

  const scheduleColumns: ColumnProps<OpsSchedule>[] = [
    { title: t('taskCenter.columns.code'), dataIndex: 'code', render: (value) => <Typography.Text code>{String(value ?? '')}</Typography.Text> },
    { title: t('taskCenter.columns.name'), dataIndex: 'name' },
    {
      title: t('taskCenter.columns.state'),
      dataIndex: 'state',
      render: (value) => (
        <Tag color={value === 'enabled' ? 'green' : 'grey'}>{t(`taskCenter.scheduleStates.${String(value ?? '')}`)}</Tag>
      ),
    },
    { title: t('taskCenter.columns.schedule'), dataIndex: 'schedule_text' },
    { title: t('taskCenter.columns.nextRunTime'), dataIndex: 'next_run_time', render: timeText },
    { title: t('taskCenter.columns.lastRunTime'), dataIndex: 'last_run_time', render: timeText },
    {
      title: t('taskCenter.columns.lastState'),
      dataIndex: 'last_state',
      render: (value) => (value ? t(`taskCenter.states.${String(value)}`) : '—'),
    },
  ];

  const tasks = tasksQuery.data?.items ?? [];
  const total = tasksQuery.data?.total ?? 0;

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('taskCenter.title')}
        subtitle={t('taskCenter.subtitle')}
        extra={<Button icon={<IconRefresh />} loading={tasksQuery.isFetching} onClick={refresh}>{t('taskCenter.refresh')}</Button>}
      />

      <Tabs activeKey={tab} onChange={setTab} type="line">
        <Tabs.TabPane tab={t('taskCenter.tasks')} itemKey="tasks" />
        <Tabs.TabPane tab={t('taskCenter.schedules')} itemKey="schedules" />
      </Tabs>

      {tab === 'tasks' ? (
        <>
          <div className="flex flex-wrap items-center gap-3">
            <Input
              value={type}
              placeholder={t('taskCenter.typePlaceholder')}
              style={{ width: 220 }}
              showClear
              onChange={(value) => {
                setType(value);
                setPage(1);
              }}
            />
            <Select
              value={state}
              placeholder={t('taskCenter.stateAll')}
              style={{ width: 150 }}
              optionList={[
                { label: t('taskCenter.stateAll'), value: '' },
                ...STATE_OPTIONS.map((value) => ({ label: t(`taskCenter.states.${value}`), value })),
              ]}
              onChange={(value) => {
                setState(String(value ?? '') as TaskState | 'dead' | '');
                setPage(1);
              }}
            />
          </div>

          {tasksQuery.isError && tasks.length === 0 ? (
            <ErrorState kind="error" error={tasksQuery.error} onRetry={refresh} showHome={false} title={t('taskCenter.loadFailed')} />
          ) : (
            <Card>
              <Table
                columns={taskColumns}
                dataSource={tasks}
                rowKey="id"
                loading={tasksQuery.isPending}
                pagination={false}
                empty={<Empty title={t('taskCenter.empty')} />}
              />
              {total > PAGE_SIZE ? (
                <div className="mt-3 flex justify-end">
                  <Pagination currentPage={page} pageSize={PAGE_SIZE} total={total} showTotal onPageChange={setPage} />
                </div>
              ) : null}
            </Card>
          )}
        </>
      ) : (
        <Card>
          <Table
            columns={scheduleColumns}
            dataSource={schedulesQuery.data?.items ?? []}
            rowKey="code"
            loading={schedulesQuery.isPending}
            pagination={false}
            empty={<Empty title={t('taskCenter.empty')} />}
          />
          {(schedulesQuery.data?.total ?? 0) > PAGE_SIZE ? (
            <div className="mt-3 flex justify-end">
              <Pagination currentPage={schedulePage} pageSize={PAGE_SIZE} total={schedulesQuery.data?.total ?? 0} showTotal onPageChange={setSchedulePage} />
            </div>
          ) : null}
        </Card>
      )}

      <SideSheet
        title={`${t('taskCenter.logs')}：${logTask?.type ?? ''}`}
        visible={logTask !== null}
        onCancel={() => setLogTask(null)}
        width={560}
      >
        {logsQuery.isPending ? (
          <Typography.Text>{t('taskCenter.logs')}…</Typography.Text>
        ) : (logsQuery.data?.items ?? []).length === 0 ? (
          <Empty title={t('taskCenter.emptyLogs')} />
        ) : (
          <div className="flex flex-col gap-3">
            {(logsQuery.data?.items ?? []).map((log) => (
              <div key={log.id} className="border-b border-[var(--semi-color-border)] pb-2">
                <div className="mb-1 flex items-center gap-2">
                  <Tag color={log.level === 'error' ? 'red' : log.level === 'warning' ? 'orange' : 'blue'}>{log.level}</Tag>
                  <Typography.Text type="tertiary" size="small">{formatDateTime(log.create_time)}</Typography.Text>
                </div>
                <Typography.Text>{log.message}</Typography.Text>
              </div>
            ))}
          </div>
        )}
      </SideSheet>
    </div>
  );
}
