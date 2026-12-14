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
  listTasks,
  rejectTask,
  returnTask,
  transferTask,
} from '../api';
import type { TaskView, WorkflowTask } from '../types';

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
  const canReturn = useCan('sand_workflow:task:return');
  const canTransfer = useCan('sand_workflow:task:transfer');

  const [action, setAction] = useState<ActionKind>('approve');
  const [comment, setComment] = useState('');
  const [returnTarget, setReturnTarget] = useState('');
  const [transferAssignee, setTransferAssignee] = useState('');
  const [addSignAssignees, setAddSignAssignees] = useState('');
  const [submitting, setSubmitting] = useState(false);

  const instanceQuery = useQuery({
    queryKey: ['sand-workflow', 'instance', task.instance_id],
    queryFn: () => getInstance(task.instance_id),
    retry: 1,
  });

  // 退回候选：实例流转时间线里出现过的前置节点。
  const returnOptions = useMemo(() => {
    const instance = instanceQuery.data;
    if (!instance) {
      return [];
    }
    const seen = new Map<string, string>();
    for (const entry of instance.timeline ?? []) {
      if (entry.node_id !== task.node_id && !seen.has(entry.node_id)) {
        seen.set(entry.node_id, entry.node_name);
      }
    }
    return [...seen.entries()].map(([value, label]) => ({ value, label }));
  }, [instanceQuery.data, task]);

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
        await returnTask(task.id, { target_node_id: returnTarget, comment: comment.trim() || undefined });
      } else if (action === 'transfer') {
        await transferTask(task.id, {
          assignee_id: Number(transferAssignee.trim()),
          comment: comment.trim() || undefined,
        });
      } else {
        await addSignTask(task.id, { assignee_ids: addSignIds, comment: comment.trim() || undefined });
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
      ? [
          { value: 'approve', label: t('task.approve') },
          { value: 'reject', label: t('task.reject') },
          { value: 'addSign', label: t('task.addSign') },
        ]
      : []),
    ...(canReturn ? [{ value: 'return', label: t('task.returnBack') }] : []),
    ...(canTransfer ? [{ value: 'transfer', label: t('task.transfer') }] : []),
  ];

  return (
    <div className="sw-quick-approval">
      <Space vertical style={{ width: '100%' }} spacing="medium">
        <Descriptions
          data={[
            { key: t('task.columnDefinition'), value: task.definition_name },
            { key: t('task.columnNode'), value: task.node_name },
            { key: t('task.columnStarter'), value: task.starter_name },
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
  const detail = detailQuery.data ?? null;

  return (
    <SideSheet title={t('task.instanceDetail')} visible={instanceId !== null} onCancel={onClose} width={520}>
      <Spin spinning={detailQuery.isPending}>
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
                { key: t('task.columnDefinition'), value: detail.definition_name },
                { key: t('task.starter'), value: detail.starter_name },
                { key: t('task.instanceState'), value: detail.state },
                { key: t('task.startTime'), value: detail.create_time },
              ]}
            />
            <Typography.Title heading={6}>{t('task.timeline')}</Typography.Title>
            <Timeline>
              {(detail.timeline ?? []).map((entry) => (
                <Timeline.Item key={entry.id} time={entry.create_time}>
                  {`${entry.node_name} · ${entry.operator_name} · ${entry.action}`}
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

const STATE_OPTIONS = ['running', 'approved', 'rejected', 'returned', 'completed', 'withdrawn', 'terminated'];

function capitalize(value: string): string {
  return value.charAt(0).toUpperCase() + value.slice(1);
}

export default function TaskCenterPage() {
  const { t } = useTranslation('plugin-sand-workflow');
  const queryClient = useQueryClient();
  const canApprove = useCan('sand_workflow:task:approve');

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

  const items: WorkflowTask[] = listQuery.data?.pages.flatMap((page) => page.items) ?? [];

  function refresh() {
    void queryClient.invalidateQueries({ queryKey: ['sand-workflow', 'tasks'] });
  }

  const viewLabel: Record<TaskView, string> = {
    todo: t('task.viewTodo'),
    done: t('task.viewDone'),
    mine: t('task.viewMine'),
    cc: t('task.viewCc'),
  };

  return (
    <Card title={t('task.centerTitle')}>
      <Tabs activeKey={view} onChange={(key) => setView(key as TaskView)}>
        {VIEWS.map((item) => (
          <Tabs.TabPane key={item} tab={viewLabel[item]} itemKey={item} />
        ))}
      </Tabs>

      <Space style={{ marginBottom: 16 }}>
        <Select
          value={state}
          onChange={(value) => setState(value as string | undefined)}
          placeholder={t('task.stateFilterPlaceholder')}
          style={{ width: 180 }}
          showClear
          optionList={STATE_OPTIONS.map((value) => ({ value, label: t(`task.state${capitalize(value)}`) }))}
        />
      </Space>

      <Spin spinning={listQuery.isPending}>
        {listQuery.isError && items.length === 0 ? (
          <Space vertical align="center" style={{ width: '100%', padding: 24 }}>
            <Typography.Text type="danger">{t('task.loadFailed')}</Typography.Text>
            <Button onClick={() => void listQuery.refetch()}>{t('task.retry')}</Button>
          </Space>
        ) : (
          <Table
            dataSource={items}
            pagination={false}
            rowKey="id"
            columns={[
              { title: t('task.columnDefinition'), dataIndex: 'definition_name' },
              { title: t('task.columnNode'), dataIndex: 'node_name' },
              { title: t('task.columnStarter'), dataIndex: 'starter_name' },
              {
                title: t('common.status'),
                dataIndex: 'state',
                render: (value: string) => <Tag>{t(`task.state${capitalize(value)}`, value)}</Tag>,
              },
              { title: t('task.columnTime'), dataIndex: 'create_time' },
              {
                title: t('common.actions'),
                width: 200,
                render: (_: unknown, record: WorkflowTask) => (
                  <Space>
                    {view === 'todo' && canApprove ? (
                      <Button size="small" theme="solid" onClick={() => setApprovalTask(record)}>
                        {t('task.quickApprove')}
                      </Button>
                    ) : null}
                    <Button size="small" theme="borderless" onClick={() => setInstanceId(record.instance_id)}>
                      {t('task.detail')}
                    </Button>
                  </Space>
                ),
              },
            ]}
          />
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
