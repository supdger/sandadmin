// sand-workflow 插件前端契约类型。所有 ID 一律按字符串处理，字段保持 snake_case，
// 形状以后端契约为准（contract/openapi.yaml 与 schema/flow-schema.json）。

export type FlowMode = 'any' | 'all' | 'ratio';

export type FlowOp = 'eq' | 'neq' | 'gt' | 'gte' | 'lt' | 'lte' | 'in' | 'contains';

export interface FlowCondition {
  field: string;
  op: FlowOp;
  value: unknown;
}

export interface FlowBranch {
  when: FlowCondition;
  next: string;
}

export interface FlowTimeout {
  minutes: number;
  action: 'remind' | 'escalate' | 'approve';
  escalate_to?: number;
}

export interface FlowNode {
  id: string;
  type: 'start' | 'approve' | 'condition' | 'parallel' | 'join' | 'end';
  name: string;
  /** 普通后继（start/approve/join）。 */
  next?: string;
  /** 审批节点：审批人 ID 列表（数值 ID，提交时保持 number[]）。 */
  assignees?: number[];
  mode?: FlowMode;
  /** mode=ratio 时的通过比例（1-100）。 */
  ratio_percent?: number;
  /** 审批节点抄送人 ID 列表。 */
  cc?: number[];
  timeout?: FlowTimeout;
  /** 条件节点分支。 */
  branches?: FlowBranch[];
  else_next?: string;
  /** 并行拆分节点的并行分支后继。 */
  nexts?: string[];
  /** 并行拆分节点对应的汇聚节点 id。 */
  join?: string;
}

export interface FlowGraph {
  version: 1;
  nodes: FlowNode[];
}

export interface PageResult<T> {
  items: T[];
  next_cursor: string | null;
}

export interface WorkflowDefinition {
  id: string;
  code: string;
  name: string;
  description: string | null;
  /** 1 启用 / 2 停用（宿主统一 status 语义）。 */
  status: number;
  current_version_id: string | null;
  create_time: string;
  update_time: string;
}

export interface WorkflowVersion {
  id: string;
  definition_id: string;
  revision: number;
  state: 'published' | 'retired';
  /** 数据库原样返回的 JSON 文本；结构化流程看 VersionDetail.flow。 */
  schema_json?: string;
  checksum?: string;
  published_by?: string | null;
  publish_time?: string | null;
  create_time?: string;
}

export interface DefinitionDetail {
  definition: WorkflowDefinition;
  current_version: WorkflowVersion | null;
}

export interface VersionDetail {
  version: WorkflowVersion;
  flow: FlowGraph;
}

export interface WorkflowInstance {
  id: string;
  version_id: string;
  title: string;
  state: string;
  business_type: string;
  business_id: string;
  started_by: string;
  variables_json?: string;
  create_time: string;
  ended_time: string | null;
}

export interface WorkflowTask {
  id: string;
  instance_id: string;
  node_key: string;
  node_name: string;
  epoch: number;
  sign_mode: FlowMode;
  assignee_id: string;
  state: string;
  acted_by: string | null;
  comment: string | null;
  instance_title: string;
  instance_state: string;
  business_type: string;
  business_id: string;
  create_time: string;
}

export interface WorkflowCopy {
  id: string;
  instance_id: string;
  node_key: string;
  node_name: string;
  recipient_id: string;
  read_time: string | null;
  instance_title: string;
  instance_state?: string;
  create_time: string;
}

export interface WorkflowRecord {
  id: string;
  node_key: string;
  node_name: string;
  action: string;
  actor_id: string | null;
  comment: string | null;
  create_time: string;
}

export interface WorkflowEvent {
  id: string;
  event_type: string;
  payload_json?: string | null;
  create_time: string;
}

export interface InstanceDetail {
  instance: WorkflowInstance;
  tasks: WorkflowTask[];
  records: WorkflowRecord[];
  copies: WorkflowCopy[];
  events: WorkflowEvent[];
}

export interface TimelineEntry {
  kind: 'record' | 'task' | 'copy';
  id: string;
  node_key: string;
  node_name: string;
  action: string;
  actor_id: string | null;
  comment: string | null;
  create_time: string;
}

export interface DefinitionPublishResult {
  definition_id: string;
  version_id: string;
  revision: number;
}

export interface ActionResult {
  state: string;
}

export type TaskView = 'todo' | 'done' | 'mine' | 'cc';
