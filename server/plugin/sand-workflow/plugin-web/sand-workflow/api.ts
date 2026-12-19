// 插件 API 封装：统一走宿主 adminClient，路径前缀 /plugin/sand-workflow。
// 写操作必须显式携带 Idempotency-Key（adminClient 对写方法也会兜底生成）。

import { adminDelete, adminGet, adminPost, adminPut } from '@/lib/adminClient';

import type {
  ActionResult,
  DefinitionDetail,
  DefinitionPublishResult,
  FlowGraph,
  PageResult,
  TaskView,
  TimelineEntry,
  VersionDetail,
  WorkflowCopy,
  WorkflowDefinition,
  WorkflowInstance,
  WorkflowTask,
  WorkflowVersion,
} from './types';

const PREFIX = '/plugin/sand-workflow';

function createIdempotencyKey(): string {
  return crypto.randomUUID();
}

export interface DefinitionListQuery {
  keyword?: string;
  status?: number;
  cursor?: string;
}

export function listDefinitions(query: DefinitionListQuery): Promise<PageResult<WorkflowDefinition>> {
  return adminGet<PageResult<WorkflowDefinition>>(`${PREFIX}/definitions`, {
    query: {
      keyword: query.keyword,
      status: query.status,
      cursor: query.cursor,
    },
  });
}

export function getDefinition(id: string): Promise<DefinitionDetail> {
  return adminGet(`${PREFIX}/definitions/${id}`);
}

export function getVersion(definitionId: string, versionId: string): Promise<VersionDetail> {
  return adminGet(`${PREFIX}/definitions/${definitionId}/versions/${versionId}`);
}

export function createDefinition(
  body: { name: string; code: string; description?: string; flow: FlowGraph },
  idempotencyKey?: string,
): Promise<DefinitionPublishResult> {
  return adminPost(`${PREFIX}/definitions`, body, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function updateDefinition(
  id: string,
  body: { name?: string; description?: string },
  idempotencyKey?: string,
): Promise<WorkflowDefinition> {
  return adminPut(`${PREFIX}/definitions/${id}`, body, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function deleteDefinition(id: string, idempotencyKey?: string): Promise<null> {
  return adminDelete(`${PREFIX}/definitions/${id}`, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function enableDefinition(id: string, idempotencyKey?: string): Promise<WorkflowDefinition> {
  return adminPost(`${PREFIX}/definitions/${id}/enable`, undefined, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function disableDefinition(id: string, idempotencyKey?: string): Promise<WorkflowDefinition> {
  return adminPost(`${PREFIX}/definitions/${id}/disable`, undefined, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function listVersions(id: string, cursor?: string): Promise<PageResult<WorkflowVersion>> {
  return adminGet<PageResult<WorkflowVersion>>(`${PREFIX}/definitions/${id}/versions`, {
    query: { cursor },
  });
}

export function publishVersion(
  id: string,
  body: { flow: FlowGraph; name?: string; description?: string },
  idempotencyKey?: string,
): Promise<DefinitionPublishResult> {
  return adminPost(`${PREFIX}/definitions/${id}/versions`, body, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function disableVersion(id: string, versionId: string, idempotencyKey?: string): Promise<{ state: string }> {
  return adminPost(`${PREFIX}/definitions/${id}/versions/${versionId}/disable`, undefined, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export interface TaskListQuery {
  view: TaskView;
  state?: string;
  cursor?: string;
}

/** todo/done 视图返回任务行，mine 返回实例行，cc 返回抄送行。 */
export type TaskViewItem<T extends TaskView> = T extends 'todo' | 'done'
  ? WorkflowTask
  : T extends 'mine'
    ? WorkflowInstance
    : WorkflowCopy;

export function listTasks<T extends TaskView>(query: TaskListQuery & { view: T }): Promise<PageResult<TaskViewItem<T>>> {
  return adminGet<PageResult<TaskViewItem<T>>>(`${PREFIX}/tasks`, {
    query: { view: query.view, state: query.state, cursor: query.cursor },
  });
}

export function getInstance(id: string): Promise<import('./types').InstanceDetail> {
  return adminGet(`${PREFIX}/instances/${id}`);
}

export function getTimeline(id: string): Promise<{ items: TimelineEntry[] }> {
  return adminGet(`${PREFIX}/instances/${id}/timeline`);
}

export function approveTask(taskId: string, comment?: string, idempotencyKey?: string): Promise<ActionResult> {
  return adminPost(`${PREFIX}/tasks/${taskId}/approvals`, { comment }, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function rejectTask(taskId: string, comment?: string, idempotencyKey?: string): Promise<ActionResult> {
  return adminPost(`${PREFIX}/tasks/${taskId}/rejections`, { comment }, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function returnTask(
  taskId: string,
  body: { target_node: string; comment?: string },
  idempotencyKey?: string,
): Promise<ActionResult> {
  return adminPost(`${PREFIX}/tasks/${taskId}/returns`, body, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function transferTask(
  taskId: string,
  body: { target_user_id: number; comment?: string },
  idempotencyKey?: string,
): Promise<ActionResult> {
  return adminPost(`${PREFIX}/tasks/${taskId}/transfers`, body, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function addSignTask(
  taskId: string,
  body: { target_user_ids: number[]; comment?: string },
  idempotencyKey?: string,
): Promise<ActionResult> {
  return adminPost(`${PREFIX}/tasks/${taskId}/add-signs`, body, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function withdrawInstance(id: string, idempotencyKey?: string): Promise<ActionResult> {
  return adminPost(`${PREFIX}/instances/${id}/withdrawals`, undefined, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function terminateInstance(id: string, idempotencyKey?: string): Promise<ActionResult> {
  return adminPost(`${PREFIX}/instances/${id}/terminations`, undefined, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}

export function readCopy(copyId: string, idempotencyKey?: string): Promise<{ read: boolean }> {
  return adminPost(`${PREFIX}/copies/${copyId}/read`, undefined, {
    idempotencyKey: idempotencyKey ?? createIdempotencyKey(),
  });
}
