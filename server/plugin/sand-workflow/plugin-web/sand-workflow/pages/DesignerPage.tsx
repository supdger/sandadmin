import { useCallback, useMemo, useState } from 'react';
import type { ReactNode } from 'react';
import {
  Banner,
  Button,
  Card,
  Dropdown,
  Input,
  InputNumber,
  Select,
  SideSheet,
  Space,
  Spin,
  Tag,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';
import { IconPlus } from '@douyinfe/semi-icons';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams } from 'react-router';

import { useQuery } from '@tanstack/react-query';

import { useCan } from '@/hooks/useCan';
import { useFormIdempotencyKey } from '@/hooks/useFormIdempotencyKey';
import { isAdminApiError } from '@/lib/adminClient';

import { createDefinition, getDefinition, getVersion, publishVersion } from '../api';
import type { FlowBranch, FlowGraph, FlowMode, FlowNode } from '../types';
import { validateFlow, type FlowIssue } from '../validation';

const NODE_TYPES: FlowNode['type'][] = ['start', 'approve', 'condition', 'parallel', 'join', 'end'];

const TYPE_COLOR: Record<FlowNode['type'], TagColor> = {
  start: 'green',
  approve: 'blue',
  condition: 'orange',
  parallel: 'violet',
  join: 'cyan',
  end: 'red',
};

function emptyGraph(): FlowGraph {
  return {
    version: 1,
    nodes: [
      { id: 'start', type: 'start', name: '开始' },
      { id: 'end', type: 'end', name: '结束' },
    ],
  };
}

function errorText(error: unknown, fallback: string): string {
  if (isAdminApiError(error) && error.message) {
    return error.message;
  }
  return fallback;
}

function parseIds(input: string): number[] {
  return input
    .split(/[,，\s]+/)
    .map((piece) => piece.trim())
    .filter(Boolean)
    .map((piece) => Number(piece))
    .filter((n) => Number.isInteger(n) && n > 0);
}

function capitalize(value: string): string {
  return value.charAt(0).toUpperCase() + value.slice(1);
}

const NODE_WIDTH = 150;
const NODE_HEIGHT = 78;
const NODE_GAP_X = 190;
const NODE_GAP_Y = 100;

function graphTargets(node: FlowNode): string[] {
  const targets: string[] = [];
  if (node.next) {
    targets.push(node.next);
  }
  if (node.type === 'condition') {
    for (const branch of node.branches ?? []) {
      if (branch.next) {
        targets.push(branch.next);
      }
    }
    if (node.else_next) {
      targets.push(node.else_next);
    }
  }
  if (node.type === 'parallel') {
    targets.push(...(node.nexts ?? []));
  }
  return [...new Set(targets)];
}

interface GraphPosition {
  node: FlowNode;
  x: number;
  y: number;
}

interface GraphLayout {
  positions: GraphPosition[];
  edges: Array<{ from: string; to: string }>;
  width: number;
  height: number;
}

function layoutFlow(nodes: FlowNode[]): GraphLayout {
  const byId = new Map(nodes.map((node) => [node.id, node]));
  const source = nodes.find((node) => node.type === 'start') ?? nodes[0];
  const depths = new Map<string, number>();
  if (source) {
    depths.set(source.id, 0);
  }
  const maxDepthLimit = Math.max(1, nodes.length);
  for (let pass = 0; pass <= nodes.length; pass += 1) {
    for (const node of nodes) {
      const depth = depths.get(node.id);
      if (depth === undefined) {
        continue;
      }
      for (const target of graphTargets(node)) {
        if (!byId.has(target) || depth + 1 > maxDepthLimit) {
          continue;
        }
        depths.set(target, Math.max(depths.get(target) ?? 0, depth + 1));
      }
    }
  }
  let maxDepth = Math.max(0, ...depths.values());
  for (const node of nodes) {
    if (!depths.has(node.id)) {
      maxDepth += 1;
      depths.set(node.id, maxDepth);
    }
  }
  const rows = new Map<number, number>();
  const positions = nodes.map((node) => {
    const depth = depths.get(node.id) ?? 0;
    const row = rows.get(depth) ?? 0;
    rows.set(depth, row + 1);
    return { node, x: 24 + depth * NODE_GAP_X, y: 24 + row * NODE_GAP_Y };
  });
  const rowCount = Math.max(1, ...rows.values());
  const edges: Array<{ from: string; to: string }> = [];
  for (const node of nodes) {
    for (const target of graphTargets(node)) {
      if (byId.has(target)) {
        edges.push({ from: node.id, to: target });
      }
    }
  }
  return {
    positions,
    edges,
    width: Math.max(720, 48 + (maxDepth + 1) * NODE_GAP_X),
    height: Math.max(220, 48 + rowCount * NODE_GAP_Y),
  };
}

/** 简单标签行：Semi 的 label 只在 Form.Field 上有，这里编辑器是受控写法，不用 Form。 */
function Field({ label, children }: { label: string; children: ReactNode }) {
  return (
    <div style={{ marginTop: 12 }}>
      <Typography.Text strong size="small" style={{ display: 'block', marginBottom: 4 }}>
        {label}
      </Typography.Text>
      {children}
    </div>
  );
}

interface NodeEditorProps {
  node: FlowNode | null;
  nodes: FlowNode[];
  onSave: (node: FlowNode) => void;
  onClose: () => void;
}

function NodeEditor({ node, nodes, onSave, onClose }: NodeEditorProps) {
  const { t } = useTranslation('plugin-sand-workflow');
  // 草稿随节点用 key 重建（见下方渲染处），useState 初始化即可，不用 effect 同步。
  const [draft, setDraft] = useState<FlowNode | null>(() =>
    node ? { ...node, branches: node.branches?.map((b) => ({ ...b })) } : null,
  );

  if (!draft) {
    return (
      <SideSheet visible={false} onCancel={onClose}>
        <div />
      </SideSheet>
    );
  }

  const others = nodes.filter((n) => n.id !== draft.id);
  const successorOptions = [
    { value: '', label: t('designer.none') },
    ...others.map((n) => ({ value: n.id, label: `${n.name ?? n.id}（${t(`designer.type${capitalize(n.type)}`)}）` })),
  ];
  const joinOptions = others
    .filter((n) => n.type === 'join')
    .map((n) => ({ value: n.id, label: n.name ?? n.id }));
  const nodeOptions = others.map((n) => ({ value: n.id, label: n.name ?? n.id }));

  function patch(partial: Partial<FlowNode>) {
    setDraft((prev) => (prev ? { ...prev, ...partial } : prev));
  }

  return (
    <SideSheet
      title={t('designer.editNode')}
      visible={node !== null}
      onCancel={onClose}
      width={440}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose}>{t('common.cancel')}</Button>
          <Button
            theme="solid"
            onClick={() => {
              if (draft) {
                onSave(draft);
              }
              onClose();
            }}
          >
            {t('common.save')}
          </Button>
        </div>
      }
    >
      <Field label={t('designer.nodeName')}>
        <Input value={draft.name ?? ''} onChange={(value) => patch({ name: value })} />
      </Field>

      {draft.type === 'approve' ? (
        <>
          <Field label={t('designer.assignees')}>
            <Input
              placeholder={t('designer.assigneesPlaceholder')}
              value={(draft.assignees ?? []).join(',')}
              onChange={(value) => patch({ assignees: parseIds(value) })}
            />
          </Field>
          <Field label={t('designer.cc')}>
            <Input
              placeholder={t('designer.ccPlaceholder')}
              value={(draft.cc ?? []).join(',')}
              onChange={(value) => patch({ cc: parseIds(value) })}
            />
          </Field>
          <Field label={t('designer.mode')}>
            <Select
              style={{ width: '100%' }}
              value={draft.mode}
              onChange={(value) => patch({ mode: value as FlowMode })}
              optionList={[
                { value: 'any', label: t('designer.modeAny') },
                { value: 'all', label: t('designer.modeAll') },
                { value: 'ratio', label: t('designer.modeRatio') },
              ]}
            />
          </Field>
          {draft.mode === 'ratio' ? (
            <Field label={t('designer.ratio')}>
              <InputNumber
                style={{ width: '100%' }}
                min={1}
                max={100}
                value={draft.ratio_percent ?? 100}
                onChange={(value) => patch({ ratio_percent: typeof value === 'number' ? value : 100 })}
              />
            </Field>
          ) : null}
        </>
      ) : null}

      {draft.type === 'parallel' ? (
        <>
          <Field label={t('designer.nexts')}>
            <Select
              style={{ width: '100%' }}
              multiple
              value={draft.nexts ?? []}
              onChange={(value) => patch({ nexts: value as string[] })}
              optionList={nodeOptions}
            />
          </Field>
          <Field label={t('designer.joinNode')}>
            <Select
              style={{ width: '100%' }}
              value={draft.join ?? ''}
              placeholder={t('designer.selectPlaceholder')}
              onChange={(value) => patch({ join: (value as string) || undefined })}
              optionList={joinOptions}
            />
          </Field>
        </>
      ) : null}

      {draft.type === 'condition' ? (
        <>
          <Field label={t('designer.branches')}>
            <div>
              {(draft.branches ?? []).map((branch, index) => (
                <Card key={index} style={{ marginBottom: 8 }}>
                  <Space vertical style={{ width: '100%' }}>
                    <Space>
                      <Input
                        placeholder={t('designer.branchField')}
                        style={{ width: 130 }}
                        value={branch.when?.field ?? ''}
                        onChange={(value) => {
                          const branches = [...(draft.branches ?? [])];
                          branches[index] = {
                            ...branches[index],
                            when: { ...branches[index].when, field: value },
                          };
                          patch({ branches });
                        }}
                      />
                      <Select
                        style={{ width: 90 }}
                        value={branch.when?.op ?? 'eq'}
                        onChange={(value) => {
                          const branches = [...(draft.branches ?? [])];
                          branches[index] = {
                            ...branches[index],
                            when: { ...branches[index].when, op: value as FlowBranch['when']['op'] },
                          };
                          patch({ branches });
                        }}
                        optionList={['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'contains'].map((op) => ({
                          value: op,
                          label: t(`designer.op${capitalize(op)}`),
                        }))}
                      />
                      <Input
                        placeholder={t('designer.branchValue')}
                        style={{ width: 110 }}
                        value={branch.when?.value === undefined || branch.when?.value === null ? '' : String(branch.when.value)}
                        onChange={(value) => {
                          const branches = [...(draft.branches ?? [])];
                          const numeric = Number(value);
                          branches[index] = {
                            ...branches[index],
                            when: {
                              ...branches[index].when,
                              value: value !== '' && Number.isFinite(numeric) ? numeric : value,
                            },
                          };
                          patch({ branches });
                        }}
                      />
                    </Space>
                    <Select
                      style={{ width: '100%' }}
                      placeholder={t('designer.branchNext')}
                      value={branch.next}
                      onChange={(value) => {
                        const branches = [...(draft.branches ?? [])];
                        branches[index] = { ...branches[index], next: value as string };
                        patch({ branches });
                      }}
                      optionList={nodeOptions}
                    />
                    <Button
                      size="small"
                      type="danger"
                      theme="borderless"
                      onClick={() => {
                        const branches = (draft.branches ?? []).filter((_, i) => i !== index);
                        patch({ branches });
                      }}
                    >
                      {t('designer.removeBranch')}
                    </Button>
                  </Space>
                </Card>
              ))}
              <Button
                size="small"
                onClick={() =>
                  patch({ branches: [...(draft.branches ?? []), { when: { field: '', op: 'eq', value: '' }, next: '' }] })
                }
              >
                {t('designer.addBranch')}
              </Button>
            </div>
          </Field>
          <Field label={t('designer.elseNext')}>
            <Select
              style={{ width: '100%' }}
              value={draft.else_next ?? ''}
              onChange={(value) => patch({ else_next: (value as string) || undefined })}
              optionList={successorOptions}
            />
          </Field>
        </>
      ) : null}

      {draft.type === 'start' || draft.type === 'approve' || draft.type === 'join' ? (
        <Field label={t('designer.next')}>
          <Select
            style={{ width: '100%' }}
            value={draft.next ?? ''}
            onChange={(value) => patch({ next: (value as string) || undefined })}
            optionList={successorOptions}
          />
        </Field>
      ) : null}

      {draft.type === 'end' ? (
        <Typography.Text type="tertiary">{t('designer.cannotEditStartEnd')}</Typography.Text>
      ) : null}
    </SideSheet>
  );
}

interface DesignerFormProps {
  definitionId?: string;
  initial: {
    name: string;
    code: string;
    description: string;
    flow: FlowGraph;
  };
}

function DesignerForm({ definitionId, initial }: DesignerFormProps) {
  const { t } = useTranslation('plugin-sand-workflow');
  const navigate = useNavigate();
  const isEdit = Boolean(definitionId);
  const idempotencyKey = useFormIdempotencyKey(true);
  const canCreate = useCan('sand_workflow:definition:create');
  const canPublish = useCan('sand_workflow:definition:publish');
  const canSubmit = isEdit ? canPublish : canCreate;

  const [flow, setFlow] = useState<FlowGraph>(initial.flow);
  const [name, setName] = useState(initial.name);
  const [code, setCode] = useState(initial.code);
  const [description, setDescription] = useState(initial.description);
  const [saving, setSaving] = useState(false);
  const [editingNode, setEditingNode] = useState<FlowNode | null>(null);
  const [counter, setCounter] = useState(1);

  const issues = useMemo(() => validateFlow(flow), [flow]);
  const nodeById = useMemo(() => new Map(flow.nodes.map((n) => [n.id, n])), [flow]);
  const graphLayout = useMemo(() => layoutFlow(flow.nodes), [flow.nodes]);

  const typeLabel = useCallback(
    (type: FlowNode['type']): string => t(`designer.type${capitalize(type)}`),
    [t],
  );

  function addNode(type: FlowNode['type']) {
    const id = `${type}_${counter}`;
    setCounter((prev) => prev + 1);
    const node: FlowNode = { id, type, name: typeLabel(type) };
    if (type === 'approve') {
      node.mode = 'any';
      node.assignees = [];
    }
    if (type === 'condition') {
      node.branches = [];
    }
    if (type === 'parallel') {
      node.nexts = [];
    }
    setFlow((prev) => ({ ...prev, nodes: [...prev.nodes, node] }));
    setEditingNode(node);
  }

  function removeNode(id: string) {
    setFlow((prev) => ({
      ...prev,
      nodes: prev.nodes
        .filter((n) => n.id !== id)
        .map((n) => {
          const copy: FlowNode = { ...n };
          if (copy.next === id) {
            delete copy.next;
          }
          if (copy.else_next === id) {
            delete copy.else_next;
          }
          if (copy.join === id) {
            delete copy.join;
          }
          if (copy.nexts) {
            copy.nexts = copy.nexts.filter((target) => target !== id);
          }
          if (copy.branches) {
            copy.branches = copy.branches.map((b) => ({ ...b, next: b.next === id ? '' : b.next }));
          }
          return copy;
        }),
    }));
  }

  function saveNode(node: FlowNode) {
    setFlow((prev) => ({
      ...prev,
      nodes: prev.nodes.map((n) => (n.id === node.id ? node : n)),
    }));
  }

  async function handlePublish() {
    if (!name.trim()) {
      Toast.warning(t('definition.nameRequired'));
      return;
    }
    if (!isEdit && !code.trim()) {
      Toast.warning(t('definition.codeRequired'));
      return;
    }
    if (issues.length > 0) {
      Toast.warning(t('designer.issueTitle', { count: issues.length }));
      return;
    }
    setSaving(true);
    try {
      if (isEdit && definitionId) {
        await publishVersion(
          definitionId,
          { flow, name: name.trim(), description: description.trim() || undefined },
          idempotencyKey,
        );
      } else {
        await createDefinition(
          { name: name.trim(), code: code.trim(), description: description.trim() || undefined, flow },
          idempotencyKey,
        );
      }
      Toast.success(t('designer.publishSuccess'));
      navigate('/plugin/sand-workflow');
    } catch (error) {
      Toast.error(errorText(error, t('common.operateFailed')));
    } finally {
      setSaving(false);
    }
  }

  const addMenu = (
    <Dropdown.Menu>
      {NODE_TYPES.filter((type) => type !== 'start' && type !== 'end').map((type) => (
        <Dropdown.Item key={type} onClick={() => addNode(type)}>
          {typeLabel(type)}
        </Dropdown.Item>
      ))}
    </Dropdown.Menu>
  );

  return (
    <Spin spinning={false}>
      <Card
        title={isEdit ? t('designer.titleEdit') : t('designer.titleNew')}
        headerExtraContent={
          <Space>
            <Button onClick={() => navigate('/plugin/sand-workflow')}>{t('common.back')}</Button>
            {canSubmit ? (
              <Button theme="solid" type="primary" loading={saving} onClick={() => void handlePublish()}>
                {t('common.publish')}
              </Button>
            ) : (
              <Typography.Text type="tertiary">{t('designer.noPermission')}</Typography.Text>
            )}
          </Space>
        }
      >
        <Card title={t('designer.basicInfo')} style={{ marginBottom: 16 }}>
          <Space wrap>
            <Input
              style={{ width: 220 }}
              placeholder={t('definition.name')}
              value={name}
              onChange={setName}
            />
            <Input
              style={{ width: 220 }}
              placeholder={t('definition.code')}
              value={code}
              onChange={setCode}
              disabled={isEdit}
            />
            <Input
              style={{ width: 320 }}
              placeholder={t('definition.description')}
              value={description}
              onChange={setDescription}
            />
          </Space>
        </Card>

        {issues.length > 0 ? (
          <Banner
            type="warning"
            fullMode={false}
            style={{ marginBottom: 16 }}
            title={t('designer.issueTitle', { count: issues.length })}
            description={
              <ul style={{ margin: 0, paddingInlineStart: 18 }}>
                {issues.map((issue: FlowIssue, index) => (
                  <li key={`${issue.code}-${issue.node_id ?? ''}-${index}`}>
                    {t(`issue.${issue.code}`, {
                      detail: issue.detail ?? issue.node_id ?? '',
                    })}
                    {issue.node_id && nodeById.has(issue.node_id)
                      ? `（${nodeById.get(issue.node_id)?.name ?? issue.node_id}）`
                      : ''}
                  </li>
                ))}
              </ul>
            }
          />
        ) : null}

        <Card
          title={t('designer.canvas')}
          headerExtraContent={
            <Dropdown trigger="click" position="bottomRight" render={addMenu}>
              <Button icon={<IconPlus />} theme="solid">
                {t('designer.addNode')}
              </Button>
            </Dropdown>
          }
        >
          <div style={{ overflowX: 'auto', paddingBottom: 8 }}>
            <div style={{ position: 'relative', width: graphLayout.width, height: graphLayout.height, minWidth: '100%' }}>
              <svg width={graphLayout.width} height={graphLayout.height} style={{ position: 'absolute', left: 0, top: 0 }}>
                <defs>
                  <marker id="sand-workflow-arrow" markerWidth="8" markerHeight="8" refX="7" refY="4" orient="auto">
                    <path d="M0,0 L8,4 L0,8 z" fill="var(--semi-color-text-2)" />
                  </marker>
                </defs>
                {graphLayout.edges.map((edge) => {
                  const from = graphLayout.positions.find((position) => position.node.id === edge.from);
                  const to = graphLayout.positions.find((position) => position.node.id === edge.to);
                  if (!from || !to) {
                    return null;
                  }
                  const startX = from.x + NODE_WIDTH;
                  const startY = from.y + NODE_HEIGHT / 2;
                  const endX = to.x;
                  const endY = to.y + NODE_HEIGHT / 2;
                  const middleX = startX + Math.max(24, (endX - startX) / 2);
                  return (
                    <path
                      key={`${edge.from}-${edge.to}`}
                      d={`M ${startX} ${startY} C ${middleX} ${startY}, ${middleX} ${endY}, ${endX - 4} ${endY}`}
                      fill="none"
                      stroke="var(--semi-color-text-2)"
                      strokeWidth={1.5}
                      markerEnd="url(#sand-workflow-arrow)"
                    />
                  );
                })}
              </svg>
              {graphLayout.positions.map(({ node, x, y }) => (
                <div
                  key={node.id}
                  data-testid={`flow-node-${node.id}`}
                  onClick={() => setEditingNode(node)}
                  style={{
                    position: 'absolute',
                    left: x,
                    top: y,
                    width: NODE_WIDTH,
                    minHeight: NODE_HEIGHT,
                    boxSizing: 'border-box',
                    border: '1px solid var(--semi-color-border)',
                    borderRadius: 8,
                    padding: 8,
                    background: 'var(--semi-color-bg-2)',
                    cursor: 'pointer',
                    boxShadow: 'var(--semi-shadow-elevated)',
                  }}
                >
                  <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: 4 }}>
                    <Tag color={TYPE_COLOR[node.type]} size="small">
                      {typeLabel(node.type)}
                    </Tag>
                    {node.type !== 'start' && node.type !== 'end' ? (
                      <Button
                        size="small"
                        type="danger"
                        theme="borderless"
                        onClick={(event) => {
                          event.stopPropagation();
                          removeNode(node.id);
                        }}
                      >
                        {t('designer.deleteNode')}
                      </Button>
                    ) : null}
                  </div>
                  <Typography.Text strong ellipsis={{ showTooltip: true }} style={{ display: 'block', marginTop: 6 }}>
                    {node.name ?? node.id}
                  </Typography.Text>
                  {node.type === 'approve' ? (
                    <Typography.Text type="tertiary" size="small" ellipsis={{ showTooltip: true }} style={{ display: 'block' }}>
                      {(node.assignees ?? []).length > 0
                        ? `${t('designer.assignees')}: ${(node.assignees ?? []).join(', ')}`
                        : t('designer.assigneesRequired')}
                    </Typography.Text>
                  ) : null}
                  <Button
                    size="small"
                    style={{ marginTop: 4 }}
                    onClick={(event) => {
                      event.stopPropagation();
                      setEditingNode(node);
                    }}
                  >
                    {t('designer.editNode')}
                  </Button>
                </div>
              ))}
            </div>
          </div>
        </Card>

        {editingNode ? (
          <NodeEditor
            key={editingNode.id}
            node={editingNode}
            nodes={flow.nodes}
            onSave={saveNode}
            onClose={() => setEditingNode(null)}
          />
        ) : (
          <NodeEditor node={null} nodes={flow.nodes} onSave={saveNode} onClose={() => setEditingNode(null)} />
        )}
      </Card>
    </Spin>
  );
}

interface DesignerLoaderProps {
  definitionId: string;
  definition: { name: string; code: string; description: string | null };
  currentVersionId: string | null;
}

function DesignerLoader({ definitionId, definition, currentVersionId }: DesignerLoaderProps) {
  const versionQuery = useQuery({
    queryKey: ['sand-workflow', 'version', definitionId, currentVersionId],
    queryFn: () => getVersion(definitionId, currentVersionId ?? ''),
    enabled: currentVersionId !== null,
    retry: 1,
  });

  if (currentVersionId !== null && versionQuery.isPending) {
    return (
      <div style={{ padding: 48, textAlign: 'center' }}>
        <Spin size="large" />
      </div>
    );
  }
  const flow =
    versionQuery.data && Array.isArray(versionQuery.data.flow?.nodes) && versionQuery.data.flow.nodes.length > 0
      ? { version: 1 as const, nodes: versionQuery.data.flow.nodes }
      : emptyGraph();
  return (
    <DesignerForm
      definitionId={definitionId}
      initial={{
        name: definition.name,
        code: definition.code,
        description: definition.description ?? '',
        flow,
      }}
    />
  );
}

export default function DesignerPage() {
  const { t } = useTranslation('plugin-sand-workflow');
  const { definitionId } = useParams<{ definitionId: string }>();

  const detailQuery = useQuery({
    queryKey: ['sand-workflow', 'definition', definitionId],
    queryFn: () => getDefinition(definitionId ?? ''),
    enabled: Boolean(definitionId),
    retry: 1,
  });

  if (!definitionId) {
    return <DesignerForm initial={{ name: '', code: '', description: '', flow: emptyGraph() }} />;
  }
  if (detailQuery.isPending) {
    return (
      <div style={{ padding: 48, textAlign: 'center' }}>
        <Spin size="large" />
      </div>
    );
  }
  if (detailQuery.isError || !detailQuery.data) {
    return (
      <Card title={t('designer.titleEdit')}>
        <Typography.Text type="danger">{t('task.loadFailed')}</Typography.Text>
      </Card>
    );
  }
  const { definition, current_version: currentVersion } = detailQuery.data;
  return (
    <DesignerLoader
      key={definition.id}
      definitionId={definitionId}
      definition={definition}
      currentVersionId={currentVersion?.id ?? null}
    />
  );
}
