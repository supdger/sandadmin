import { useMemo, useState } from 'react';
import {
  Button,
  Card,
  Descriptions,
  Input,
  Radio,
  Select,
  SideSheet,
  Space,
  Spin,
  Table,
  Tabs,
  Tag,
  TextArea,
  Timeline,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { useInfiniteQuery, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { useCan } from '@/hooks/useCan';
import { isAdminApiError } from '@/lib/adminClient';

import {
  addSignTask,
  approveTask,
  getInstance,
  getTimeline,
  listTasks,
  readCopy,
  rejectTask,
  returnTask,
  transferTask,
} from '../api';
import type {
  TaskView,
  WorkflowCopy,
  WorkflowInstance,
  WorkflowTask,
} from '../types';

function errorText(error: unknown, fallback: string): string {
  if (isAdminApiError(error) && error.message) {
    return error.message;
  }
  return fallback;
}

type ActionKind = 'approve' | 'reject' | 'return' | 'transfer' | 'addSign';

interface QuickApprovalFormProps {
  task: WorkflowTask;
  onClose: (changed: boolean) => void;
}

/** 表单状态随 task 用 key 重建，不用 effect 重置。 */
function QuickApprovalForm({ task, onClose }: QuickApprovalFormProps) {
  const { t } = useTranslation('plugin-sand-workflow');
  const canApprove = useCan('sand_workflow:task:approve');
  const canReject = useCan('sand_workflow:task:reject');
  const canAddSign = useCan('sand_workflow:task:addsign');
  const canReturn = useCan('sand_workflow:task:return');
  const canTransfer = useCan('sand_workflow:task:transfer');

  const firstAction: ActionKind = canApprove
    ? 'approve'
    : canReject
      ? 'reject'
      : canReturn
        ? 'return'
        : canTransfer
          ? 'transfer'
          : 'addSign';
  const [action, setAction] = useState<ActionKind>(firstAction);
  const [comment, setComment] = useState('');
  const [returnTarget, setReturnTarget] = useState('');
  const [transferAssignee, setTransferAssignee] = useState('');
  const [addSignAssignees, setAddSignAssignees] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const timelineQuery = useQuery({
    queryKey: ['sand-workflow', 'timeline', task.instance_id],
    queryFn: () => getTimeline(task.instance_id),
    retry: 1,
  });

  // 退回候选：流转时间线里出现过的前置节点。
  const returnOptions = useMemo(() => {
    const items = timelineQuery.data?.items;
    if (!items) {
      return [];
    }
    const seen = new Map<string, string>();
    for (const entry of items) {
      if (entry.node_key !== task.node_key && !seen.has(entry.node_key)) {
        seen.set(entry.node_key, entry.node_name);
      }
    }
    return [...seen.entries()].map(([value, label]) => ({ value, label }));
  }, [timelineQuery.data, task]);

  async function handleSubmit() {
    if (action === 'reject' && !comment.trim()) {
      Toast.warning(t('task.rejectCommentRequired'));
      return;
    }
    if (action === 'return' && !returnTarget) {
      Toast.warning(t('task.returnTargetRequired'));
      return;
    }
    if (action === 'transfer' && !/^\d+$/.test(transferAssignee.trim())) {
      Toast.warning(t('task.transferAssigneeRequired'));
      return;
    }
    const addSignIds = addSignAssignees
      .split(/[,，\s]+/)
      .map((piece) => piece.trim())
      .filter((piece) => /^\d+$/.test(piece))
      .map(Number);
    if (action === 'addSign' && addSignIds.length === 0) {
      Toast.warning(t('task.addSignAssigneesRequired'));
      return;
    }

    setSubmitting(true);
    try {
      if (action === 'approve') {
        await approveTask(task.id, comment.trim() || undefined);
      } else if (action === 'reject') {
        await rejectTask(task.id, comment.trim());
      } else if (action === 'return') {
        await returnTask(task.id, { target_node: returnTarget, comment: comment.trim() || undefined });
      } else if (action === 'transfer') {
        await transferTask(task.id, {
          target_user_id: Number(transferAssignee.trim()),
          comment: comment.trim() || undefined,
        });
      } else {
        await addSignTask(task.id, { target_user_ids: addSignIds, comment: comment.trim() || undefined });
      }
      Toast.success(t('task.actionSuccess'));
      onClose(true);
    } catch (error) {
      Toast.error(errorText(error, t('common.operateFailed')));
    } finally {
      setSubmitting(false);
    }
  }

  const actionOptions = [
    ...(canApprove
      ? [{ value: 'approve', label: t('task.approve') }] : []),
    ...(canReject ? [{ value: 'reject', label: t('task.reject') }] : []),
    ...(canAddSign ? [{ value: 'addSign', label: t('task.addSign') }] : []),
    ...(canReturn ? [{ value: 'return', label: t('task.returnBack') }] : []),
    ...(canTransfer ? [{ value: 'transfer', label: t('task.transfer') }] : []),
  ];

  return (
    <div className="sw-quick-approval">
      <Space vertical style={{ width: '100%' }} spacing="medium">
        <Descriptions
          data={[
            { key: t('task.columnDefinition'), value: task.instance_title },
            { key: t('task.columnNode'), value: task.node_name },
            { key: t('task.assignee'), value: task.assignee_id },
          ]}
        />
        <Radio.Group
          type="button"
          value={action}
          onChange={(event) => setAction(event.target.value as ActionKind)}
          options={actionOptions}
        />
        {action === 'return' ? (
          <Select
            className="sw-return-select"
            getPopupContainer={() => document.querySelector('.sw-quick-approval') as HTMLElement ?? document.body}
            style={{ width: '100%' }}
            placeholder={t('task.returnTarget')}
            value={returnTarget}
            onChange={(value) => setReturnTarget(value as string)}
            optionList={returnOptions}
          />
        ) : null}
        {action === 'transfer' ? (
          <Input
            placeholder={t('task.transferAssignee')}
            value={transferAssignee}
            onChange={setTransferAssignee}
          />
        ) : null}
        {action === 'addSign' ? (
          <Input
            placeholder={t('task.addSignAssignees')}
            value={addSignAssignees}
            onChange={setAddSignAssignees}
          />
        ) : null}
        <TextArea
          placeholder={t('task.commentPlaceholder')}
          value={comment}
          onChange={setComment}
          rows={3}
        />
        <div className="flex justify-end gap-2">
          <Button onClick={() => onClose(false)}>{t('common.cancel')}</Button>
          <Button theme="solid" type="primary" loading={submitting} onClick={() => void handleSubmit()}>
            {t('common.confirm')}
          </Button>
        </div>
      </Space>
    </div>
  );
}

interface QuickApprovalDrawerProps {
  task: WorkflowTask | null;
  onClose: (changed: boolean) => void;
}

function QuickApprovalDrawer({ task, onClose }: QuickApprovalDrawerProps) {
  const { t } = useTranslation('plugin-sand-workflow');
  return (
    <SideSheet
      title={t('task.quickApprove')}
      visible={task !== null}
      onCancel={() => onClose(false)}
      width={440}
    >
      {task ? <QuickApprovalForm key={task.id} task={task} onClose={onClose} /> : null}
    </SideSheet>
  );
}

interface InstanceDrawerProps {
  instanceId: string | null;
  onClose: () => void;
}

function InstanceDrawer({ instanceId, onClose }: InstanceDrawerProps) {
  const { t } = useTranslation('plugin-sand-workflow');
  const detailQuery = useQuery({
    queryKey: ['sand-workflow', 'instance', instanceId],
    queryFn: () => getInstance(instanceId ?? ''),
    enabled: instanceId !== null,
    retry: 1,
  });
  const timelineQuery = useQuery({
    queryKey: ['sand-workflow', 'timeline', instanceId],
    queryFn: () => getTimeline(instanceId ?? ''),
    enabled: instanceId !== null,
    retry: 1,
  });
  const detail = detailQuery.data ?? null;
  const timelineItems = timelineQuery.data?.items ?? [];

  return (
    <SideSheet title={t('task.instanceDetail')} visible={instanceId !== null} onCancel={onClose} width={520}>
      <Spin spinning={detailQuery.isPending || timelineQuery.isPending}>
        {detailQuery.isError && !detailQuery.isPending ? (
          <Space vertical align="center" style={{ width: '100%', padding: 24 }}>
            <Typography.Text type="danger">{t('task.loadFailed')}</Typography.Text>
            <Button onClick={() => void detailQuery.refetch()}>{t('task.retry')}</Button>
          </Space>
        ) : null}
        {detail ? (
          <Space vertical style={{ width: '100%' }} spacing="medium">
            <Descriptions
              data={[
                { key: t('task.columnDefinition'), value: detail.instance.title },
                { key: t('task.starter'), value: detail.instance.started_by },
                { key: t('task.instanceState'), value: t(`task.state${translationPart(detail.instance.state)}`, detail.instance.state) },
                { key: t('task.startTime'), value: detail.instance.create_time },
              ]}
            />
            <Typography.Title heading={6}>{t('task.timeline')}</Typography.Title>
            <Timeline>
              {timelineItems.map((entry) => (
                <Timeline.Item key={entry.id} time={entry.create_time}>
                  {`${entry.node_name} · ${entry.actor_id ?? '-'} · ${t(`task.action${translationPart(entry.action)}`, entry.action)}`}
                  {entry.comment ? `：${entry.comment}` : ''}
                </Timeline.Item>
              ))}
            </Timeline>
          </Space>
        ) : null}
      </Spin>
    </SideSheet>
  );
}

const VIEWS: TaskView[] = ['todo', 'done', 'mine', 'cc'];

const STATE_OPTIONS = ['running', 'completed', 'rejected', 'withdrawn', 'terminated'];

function capitalize(value: string): string {
  return value.charAt(0).toUpperCase() + value.slice(1);
}

function translationPart(value: string): string {
  return value.split('_').map(capitalize).join('');
}

type ViewRow = WorkflowTask | WorkflowInstance | WorkflowCopy;

function rowInstanceId(row: ViewRow): string {
  return 'instance_id' in row ? row.instance_id : row.id;
}

export default function TaskCenterPage() {
  const { t } = useTranslation('plugin-sand-workflow');
  const queryClient = useQueryClient();
  const canApprove = useCan('sand_workflow:task:approve');
  const canReject = useCan('sand_workflow:task:reject');
  const canAddSign = useCan('sand_workflow:task:addsign');
  const canReturn = useCan('sand_workflow:task:return');
  const canTransfer = useCan('sand_workflow:task:transfer');
  const canAct = canApprove || canReject || canAddSign || canReturn || canTransfer;

  const [view, setView] = useState<TaskView>('todo');
  const [state, setState] = useState<string | undefined>(undefined);
  const [approvalTask, setApprovalTask] = useState<WorkflowTask | null>(null);
  const [instanceId, setInstanceId] = useState<string | null>(null);

  const listQuery = useInfiniteQuery({
    queryKey: ['sand-workflow', 'tasks', view, state] as const,
    queryFn: ({ pageParam }) => listTasks({ view, state, cursor: pageParam }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.next_cursor ?? undefined,
  });

  const items = (listQuery.data?.pages.flatMap((page) => page.items) ?? []) as ViewRow[];

  function refresh() {
    void queryClient.invalidateQueries({ queryKey: ['sand-workflow', 'tasks'] });
  }

  async function handleReadCopy(row: WorkflowCopy) {
    try {
      await readCopy(row.id);
      Toast.success(t('task.markReadSuccess'));
      refresh();
    } catch (error) {
      Toast.error(errorText(error, t('common.operateFailed')));
    }
  }

  const viewLabel: Record<TaskView, string> = {
    todo: t('task.viewTodo'),
    done: t('task.viewDone'),
    mine: t('task.viewMine'),
    cc: t('task.viewCc'),
  };

  const isTaskRowView = view === 'todo' || view === 'done';

  const columns = [
    {
      title: t('task.columnDefinition'),
      dataIndex: 'title',
      render: (_: unknown, row: ViewRow) =>
        isTaskRowView || view === 'cc'
          ? (row as WorkflowTask | WorkflowCopy).instance_title
          : (row as WorkflowInstance).title,
    },
    {
      title: t('task.columnNode'),
      dataIndex: 'node_name',
      render: (_: unknown, row: ViewRow) =>
        view === 'mine' ? '-' : ((row as WorkflowTask | WorkflowCopy).node_name ?? '-'),
    },
    {
      title: t('common.status'),
      dataIndex: 'state',
      render: (_: unknown, row: ViewRow) => {
        const value =
          view === 'mine'
            ? (row as WorkflowInstance).state
            : view === 'cc'
              ? ((row as WorkflowCopy).instance_state ?? '')
              : (row as WorkflowTask).state;
        return value === '' ? '-' : <Tag>{t(`task.state${translationPart(value)}`, value)}</Tag>;
      },
    },
    ...(view === 'cc'
      ? [
          {
            title: t('task.readTime'),
            dataIndex: 'read_time',
            render: (_: unknown, row: ViewRow) => {
              const readTime = (row as WorkflowCopy).read_time;
              return readTime ?? t('task.unread');
            },
          },
        ]
      : []),
    { title: t('task.columnTime'), dataIndex: 'create_time' },
    {
      title: t('common.actions'),
      width: 200,
      render: (_: unknown, row: ViewRow) => (
        <Space>
          {view === 'todo' && canAct ? (
            <Button size="small" theme="solid" onClick={() => setApprovalTask(row as WorkflowTask)}>
              {t('task.quickApprove')}
            </Button>
          ) : null}
          {view === 'cc' && !(row as WorkflowCopy).read_time ? (
            <Button size="small" theme="borderless" onClick={() => void handleReadCopy(row as WorkflowCopy)}>
              {t('task.markRead')}
            </Button>
          ) : null}
          <Button size="small" theme="borderless" onClick={() => setInstanceId(rowInstanceId(row))}>
            {t('task.detail')}
          </Button>
        </Space>
      ),
    },
  ];

  return (
    <Card title={t('task.centerTitle')}>
      <Tabs
        activeKey={view}
        onChange={(key) => {
          setView(key as TaskView);
          setState(undefined);
        }}
      >
        {VIEWS.map((item) => (
          <Tabs.TabPane key={item} tab={viewLabel[item]} itemKey={item} />
        ))}
      </Tabs>

      {view === 'mine' ? (
        <Space style={{ marginBottom: 16 }}>
          <Select
            value={state}
            onChange={(value) => setState(value as string | undefined)}
            placeholder={t('task.stateFilterPlaceholder')}
            style={{ width: 180 }}
            showClear
            optionList={STATE_OPTIONS.map((value) => ({ value, label: t(`task.state${translationPart(value)}`) }))}
          />
        </Space>
      ) : null}

      <Spin spinning={listQuery.isPending}>
        {listQuery.isError && items.length === 0 ? (
          <Space vertical align="center" style={{ width: '100%', padding: 24 }}>
            <Typography.Text type="danger">{t('task.loadFailed')}</Typography.Text>
            <Button onClick={() => void listQuery.refetch()}>{t('task.retry')}</Button>
          </Space>
        ) : (
          <Table dataSource={items} pagination={false} rowKey="id" columns={columns} />
        )}
      </Spin>
      {listQuery.hasNextPage ? (
        <Button
          block
          style={{ marginTop: 12 }}
          onClick={() => void listQuery.fetchNextPage()}
          loading={listQuery.isFetchingNextPage}
        >
          {t('common.loadMore')}
        </Button>
      ) : items.length > 0 ? (
        <Typography.Text type="tertiary" size="small" style={{ display: 'block', marginTop: 12, textAlign: 'center' }}>
          {t('common.noMore')}
        </Typography.Text>
      ) : null}

      <QuickApprovalDrawer
        task={approvalTask}
        onClose={(changed) => {
          setApprovalTask(null);
          if (changed) {
            refresh();
          }
        }}
      />
      <InstanceDrawer instanceId={instanceId} onClose={() => setInstanceId(null)} />
    </Card>
  );
}
