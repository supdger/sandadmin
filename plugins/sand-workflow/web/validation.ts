// 流程图本地实时校验：JSON Schema 形状 + 图语义（无环、单开始、结束可达、
// 并行必须有汇聚、审批人必填、后继引用必须存在）。
// 返回机器可断定的 issue code，文案由 zh-CN locale 渲染，测试直接断言 code。

import type { FlowGraph, FlowNode } from './types';

export interface FlowIssue {
  code:
    | 'flow_empty'
    | 'no_start'
    | 'multi_start'
    | 'no_end'
    | 'end_unreachable'
    | 'cycle'
    | 'missing_ref'
    | 'approve_assignees_required'
    | 'approve_mode_required'
    | 'parallel_nexts_required'
    | 'parallel_join_missing'
    | 'parallel_branch_unreachable'
    | 'join_without_parallel'
    | 'condition_branch_incomplete'
    | 'duplicate_node_id';
  /** 出问题的节点 id（能定位时）。 */
  node_id?: string;
  /** 补充信息（如缺失引用目标、重复 id）。 */
  detail?: string;
}

function successors(node: FlowNode): string[] {
  const out: string[] = [];
  if (node.next) {
    out.push(node.next);
  }
  if (node.type === 'condition') {
    for (const branch of node.branches ?? []) {
      if (branch.next) {
        out.push(branch.next);
      }
    }
    if (node.else_next) {
      out.push(node.else_next);
    }
  }
  if (node.type === 'parallel') {
    for (const target of node.nexts ?? []) {
      out.push(target);
    }
  }
  return out;
}

export function validateFlow(flow: FlowGraph): FlowIssue[] {
  const issues: FlowIssue[] = [];
  const nodes = flow.nodes ?? [];
  if (nodes.length === 0) {
    return [{ code: 'flow_empty' }];
  }

  const byId = new Map<string, FlowNode>();
  for (const node of nodes) {
    if (byId.has(node.id)) {
      issues.push({ code: 'duplicate_node_id', node_id: node.id, detail: node.id });
    }
    byId.set(node.id, node);
  }

  const starts = nodes.filter((n) => n.type === 'start');
  if (starts.length === 0) {
    issues.push({ code: 'no_start' });
  } else if (starts.length > 1) {
    issues.push({ code: 'multi_start' });
  }

  const ends = nodes.filter((n) => n.type === 'end');
  if (ends.length === 0) {
    issues.push({ code: 'no_end' });
  }

  // 形状校验：引用存在、审批人必填、并行结构完整。
  for (const node of nodes) {
    for (const target of successors(node)) {
      if (!byId.has(target)) {
        issues.push({ code: 'missing_ref', node_id: node.id, detail: target });
      }
    }
    if (node.type === 'approve') {
      if (!node.assignees || node.assignees.length === 0) {
        issues.push({ code: 'approve_assignees_required', node_id: node.id });
      }
      if (!node.mode) {
        issues.push({ code: 'approve_mode_required', node_id: node.id });
      }
    }
    if (node.type === 'parallel') {
      if (!node.nexts || node.nexts.length < 2) {
        issues.push({ code: 'parallel_nexts_required', node_id: node.id });
      }
      if (!node.join || !byId.has(node.join) || byId.get(node.join)?.type !== 'join') {
        issues.push({ code: 'parallel_join_missing', node_id: node.id });
      } else {
        for (const branch of node.nexts ?? []) {
          const pending = [branch];
          const seen = new Set<string>();
          let reachesJoin = branch === node.join;
          while (!reachesJoin && pending.length > 0) {
            const current = byId.get(pending.pop() as string);
            if (!current || seen.has(current.id)) {
              continue;
            }
            seen.add(current.id);
            for (const target of successors(current)) {
              if (target === node.join) {
                reachesJoin = true;
                break;
              }
              if (byId.has(target) && !seen.has(target)) {
                pending.push(target);
              }
            }
          }
          if (!reachesJoin) {
            issues.push({ code: 'parallel_branch_unreachable', node_id: node.id, detail: branch });
          }
        }
      }
    }
    if (node.type === 'condition') {
      const branches = node.branches ?? [];
      const incomplete =
        branches.length === 0 || branches.some((b) => !b.when?.field || !b.when?.op || !b.next);
      if (incomplete || !node.else_next) {
        issues.push({ code: 'condition_branch_incomplete', node_id: node.id });
      }
    }
  }

  // join 节点必须被某个 parallel 节点的 join 字段指到。
  const joinTargets = new Set(
    nodes.filter((n) => n.type === 'parallel' && n.join).map((n) => n.join as string),
  );
  for (const node of nodes) {
    if (node.type === 'join' && !joinTargets.has(node.id)) {
      issues.push({ code: 'join_without_parallel', node_id: node.id });
    }
  }

  // 图语义：从 start 可达性 + 无环 + 结束可达。
  if (starts.length >= 1) {
    const start = starts[0];
    const reachable = new Set<string>();
    const stack = [start.id];
    while (stack.length > 0) {
      const id = stack.pop() as string;
      if (reachable.has(id)) {
        continue;
      }
      reachable.add(id);
      const node = byId.get(id);
      if (node) {
        for (const target of successors(node)) {
          if (byId.has(target)) {
            stack.push(target);
          }
        }
      }
    }

    // 环检测：从每个节点的后继出发 DFS，能回到该节点即环（含自环）。
    for (const node of nodes) {
      const seen = new Set<string>();
      const stack: string[] = [];
      for (const target of successors(node)) {
        if (target === node.id) {
          seen.add('__cycle__');
          break;
        }
        if (byId.has(target)) {
          stack.push(target);
        }
      }
      let cyclic = seen.has('__cycle__');
      while (!cyclic && stack.length > 0) {
        const id = stack.pop() as string;
        if (seen.has(id)) {
          continue;
        }
        seen.add(id);
        const current = byId.get(id);
        if (!current) {
          continue;
        }
        for (const target of successors(current)) {
          if (target === node.id) {
            cyclic = true;
            break;
          }
          if (!seen.has(target) && byId.has(target)) {
            stack.push(target);
          }
        }
      }
      if (cyclic) {
        issues.push({ code: 'cycle', node_id: node.id });
      }
    }

    // 至少一个结束节点从 start 可达；存在的结束节点中不可达的要提示。
    const reachableEnds = ends.filter((n) => reachable.has(n.id));
    if (ends.length > 0 && reachableEnds.length === 0) {
      issues.push({ code: 'end_unreachable' });
    }
  }

  return issues;
}
