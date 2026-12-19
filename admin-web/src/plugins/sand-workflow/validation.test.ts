import { describe, expect, it } from 'vitest';

import type { FlowGraph } from './types';
import { validateFlow } from './validation';

function validGraph(): FlowGraph {
  return {
    version: 1,
    nodes: [
      { id: 'start', type: 'start', name: '开始', next: 'a1' },
      { id: 'a1', type: 'approve', name: '审批', assignees: [1], mode: 'any', next: 'end' },
      { id: 'end', type: 'end', name: '结束' },
    ],
  };
}

describe('validateFlow', () => {
  it('passes a minimal valid flow', () => {
    expect(validateFlow(validGraph())).toEqual([]);
  });

  it('flags cycles', () => {
    const graph = validGraph();
    const a1 = graph.nodes.find((n) => n.id === 'a1');
    if (a1) {
      a1.next = 'start';
    }
    const codes = validateFlow(graph).map((i) => i.code);
    expect(codes).toContain('cycle');
  });

  it('flags self loops as cycles', () => {
    const graph = validGraph();
    const a1 = graph.nodes.find((n) => n.id === 'a1');
    if (a1) {
      a1.next = 'a1';
    }
    const codes = validateFlow(graph).map((i) => i.code);
    expect(codes).toContain('cycle');
  });

  it('requires assignees on approve nodes', () => {
    const graph = validGraph();
    const a1 = graph.nodes.find((n) => n.id === 'a1');
    if (a1) {
      a1.assignees = [];
    }
    const codes = validateFlow(graph).map((i) => i.code);
    expect(codes).toContain('approve_assignees_required');
  });

  it('flags parallel split without a join node', () => {
    const graph: FlowGraph = {
      version: 1,
      nodes: [
        { id: 'start', type: 'start', name: '开始', next: 'p1' },
        {
          id: 'p1',
          type: 'parallel',
          name: '并行',
          nexts: ['a1', 'a2'],
        },
        { id: 'a1', type: 'approve', name: '审批', assignees: [1], mode: 'any', next: 'end' },
        { id: 'a2', type: 'approve', name: '审批2', assignees: [2], mode: 'any', next: 'end' },
        { id: 'end', type: 'end', name: '结束' },
      ],
    };
    const codes = validateFlow(graph).map((i) => i.code);
    expect(codes).toContain('parallel_join_missing');
  });

  it('flags a parallel branch that bypasses the join node', () => {
    const graph: FlowGraph = {
      version: 1,
      nodes: [
        { id: 'start', type: 'start', name: '开始', next: 'p1' },
        { id: 'p1', type: 'parallel', name: '并行', nexts: ['a1', 'a2'], join: 'j1' },
        { id: 'a1', type: 'approve', name: '审批1', assignees: [1], mode: 'any', next: 'j1' },
        { id: 'a2', type: 'approve', name: '审批2', assignees: [2], mode: 'any', next: 'end' },
        { id: 'j1', type: 'join', name: '汇聚', next: 'end' },
        { id: 'end', type: 'end', name: '结束' },
      ],
    };
    expect(validateFlow(graph).map((issue) => issue.code)).toContain('parallel_branch_unreachable');
  });

  it('accepts parallel split wired to a join node', () => {
    const graph: FlowGraph = {
      version: 1,
      nodes: [
        { id: 'start', type: 'start', name: '开始', next: 'p1' },
        { id: 'p1', type: 'parallel', name: '并行', nexts: ['a1', 'a2'], join: 'j1' },
        { id: 'a1', type: 'approve', name: '审批1', assignees: [1], mode: 'any', next: 'j1' },
        { id: 'a2', type: 'approve', name: '审批2', assignees: [2], mode: 'any', next: 'j1' },
        { id: 'j1', type: 'join', name: '汇聚', next: 'end' },
        { id: 'end', type: 'end', name: '结束' },
      ],
    };
    expect(validateFlow(graph)).toEqual([]);
  });

  it('flags missing start, multiple starts and unreachable end', () => {
    const noStart = validGraph().nodes.filter((n) => n.type !== 'start');
    expect(validateFlow({ version: 1, nodes: noStart }).map((i) => i.code)).toContain('no_start');

    const multi = validGraph();
    multi.nodes.push({ id: 'start2', type: 'start', name: '开始2' });
    expect(validateFlow(multi).map((i) => i.code)).toContain('multi_start');

    const unreachable: FlowGraph = {
      version: 1,
      nodes: [
        { id: 'start', type: 'start', name: '开始' },
        { id: 'end', type: 'end', name: '结束' },
      ],
    };
    expect(validateFlow(unreachable).map((i) => i.code)).toContain('end_unreachable');
  });

  it('flags references to missing nodes', () => {
    const graph = validGraph();
    const a1 = graph.nodes.find((n) => n.id === 'a1');
    if (a1) {
      a1.next = 'ghost';
    }
    const codes = validateFlow(graph).map((i) => i.code);
    expect(codes).toContain('missing_ref');
  });

  it('flags incomplete condition branches', () => {
    const graph: FlowGraph = {
      version: 1,
      nodes: [
        { id: 'start', type: 'start', name: '开始', next: 'c1' },
        { id: 'c1', type: 'condition', name: '条件', branches: [{ when: { field: '', op: 'eq', value: 1 }, next: 'end' }] },
        { id: 'end', type: 'end', name: '结束' },
      ],
    };
    const codes = validateFlow(graph).map((i) => i.code);
    expect(codes).toContain('condition_branch_incomplete');
  });
});
