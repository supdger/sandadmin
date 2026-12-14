// 插件 API 封装：统一走宿主 adminClient，路径前缀 /plugin/sand-workflow。
// 写操作必须显式携带 Idempotency-Key（adminClient 对写方法也会兜底生成）。

import { adminDelete, adminGet, adminPost, adminPut } from '@/lib/adminClient';

import type {
  FlowGraph,
  PageResult,
  TaskView,
  WorkflowDefinition,
  WorkflowInstanceDetail,
  WorkflowTask,
  WorkflowVersion,
} from './types';

const PREFIX = '/plugin/sand-workflow';

function newIdempotencyKey(): string {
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

export function getDefinition(id: string): Promise<WorkflowDefinition & { flow?: FlowGraph }> {
  return adminGet(`${PREFIX}/definitions/${id}`);
}

export function createDefinition(
  body: { name: string; code: string; description?: string; flow: FlowGraph },
  idempotencyKey?: string,
): Promise<WorkflowDefinition> {
  return adminPost(`${PREFIX}/definitions`, body, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function updateDefinition(
  id: string,
  body: { name?: string; description?: string },
  idempotencyKey?: string,
): Promise<WorkflowDefinition> {
  return adminPut(`${PREFIX}/definitions/${id}`, body, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function deleteDefinition(id: string, idempotencyKey?: string): Promise<null> {
  return adminDelete(`${PREFIX}/definitions/${id}`, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function enableDefinition(id: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/definitions/${id}/enable`, undefined, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function disableDefinition(id: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/definitions/${id}/disable`, undefined, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function listVersions(id: string, cursor?: string): Promise<PageResult<WorkflowVersion>> {
  return adminGet<PageResult<WorkflowVersion>>(`${PREFIX}/definitions/${id}/versions`, {
    query: { cursor },
  });
}

export function publishVersion(
  id: string,
  body: { flow: FlowGraph },
  idempotencyKey?: string,
): Promise<WorkflowVersion> {
  return adminPost(`${PREFIX}/definitions/${id}/versions`, body, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function disableVersion(id: string, versionId: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/definitions/${id}/versions/${versionId}/disable`, undefined, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export interface TaskListQuery {
  view: TaskView;
  state?: string;
  cursor?: string;
}

export function listTasks(query: TaskListQuery): Promise<PageResult<WorkflowTask>> {
  return adminGet<PageResult<WorkflowTask>>(`${PREFIX}/tasks`, {
    query: { view: query.view, state: query.state, cursor: query.cursor },
  });
}

export function getInstance(id: string): Promise<WorkflowInstanceDetail> {
  return adminGet(`${PREFIX}/instances/${id}`);
}

export function approveTask(taskId: string, comment?: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/tasks/${taskId}/approvals`, { comment }, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function rejectTask(taskId: string, comment?: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/tasks/${taskId}/rejections`, { comment }, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function returnTask(
  taskId: string,
  body: { target_node_id: string; comment?: string },
  idempotencyKey?: string,
): Promise<null> {
  return adminPost(`${PREFIX}/tasks/${taskId}/returns`, body, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function transferTask(
  taskId: string,
  body: { assignee_id: number; comment?: string },
  idempotencyKey?: string,
): Promise<null> {
  return adminPost(`${PREFIX}/tasks/${taskId}/transfers`, body, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function addSignTask(
  taskId: string,
  body: { assignee_ids: number[]; comment?: string },
  idempotencyKey?: string,
): Promise<null> {
  return adminPost(`${PREFIX}/tasks/${taskId}/add-signs`, body, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function withdrawInstance(id: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/instances/${id}/withdrawals`, undefined, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}

export function terminateInstance(id: string, idempotencyKey?: string): Promise<null> {
  return adminPost(`${PREFIX}/instances/${id}/terminations`, undefined, {
    idempotencyKey: idempotencyKey ?? newIdempotencyKey(),
  });
}
