// sand-workflow 插件前端契约类型。所有 ID 一律按字符串处理，字段保持 snake_case。

export type FlowMode = 'any' | 'all' | 'ratio';

export interface FlowBranch {
  /** 条件表达式（如 amount > 1000）。 */
  condition: string;
  next: string;
}

export interface FlowNode {
  id: string;
  type: 'start' | 'approve' | 'condition' | 'parallel' | 'join' | 'end';
  name?: string;
  /** 普通后继（start/approve/join）。 */
  next?: string;
  /** 审批节点：审批人 ID 列表（数值 ID，提交时保持 number[]）。 */
  assignees?: number[];
  mode?: FlowMode;
  /** mode=ratio 时的通过比例（0-100）。 */
  ratio?: number;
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
  latest_version: number | null;
  create_time: string;
  update_time: string;
}

export interface WorkflowVersion {
  id: string;
  definition_id: string;
  version: number;
  status: number;
  flow: FlowGraph;
  create_time: string;
}

export interface WorkflowInstance {
  id: string;
  definition_id: string;
  definition_name: string;
  version: number;
  /** running/completed/withdrawn/terminated 等流转状态。 */
  state: string;
  starter_id: string;
  starter_name: string;
  create_time: string;
  update_time: string;
}

export interface WorkflowTask {
  id: string;
  instance_id: string;
  definition_id: string;
  definition_name: string;
  node_id: string;
  node_name: string;
  state: string;
  assignee_id: string;
  assignee_name: string;
  starter_name: string;
  create_time: string;
  update_time: string;
}

export interface FlowTimelineEntry {
  id: string;
  node_id: string;
  node_name: string;
  action: string;
  operator_name: string;
  comment: string | null;
  create_time: string;
}

export interface WorkflowInstanceDetail extends WorkflowInstance {
  flow?: FlowGraph;
  timeline: FlowTimelineEntry[];
}

export type TaskView = 'todo' | 'done' | 'mine' | 'cc';
