import { useMemo, useState, type ReactNode } from 'react';

import {
  Banner,
  Button,
  Card,
  Checkbox,
  Divider,
  Input,
  Select,
  Table,
  TextArea,
  Typography,
} from '@douyinfe/semi-ui';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useTranslation } from 'react-i18next';

import { readJsonPointer, writeJsonPointer } from './surface';
import type { A2uiActionEvent, A2uiComponent, A2uiSurface, JsonObject, JsonValue } from './types';
import {
  A2UI_DEPTH_LIMIT,
  A2UI_EXPANSION_LIMIT,
  validateA2uiComponent,
  validateTableRowKeys,
} from './validation';

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function bindingPath(value: unknown): string | null {
  if (isRecord(value) && typeof value['@path'] === 'string') {
    return value['@path'];
  }
  return null;
}

function textOf(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (typeof value === 'string') return value;
  if (typeof value === 'number' || typeof value === 'boolean') return String(value);
  return JSON.stringify(value);
}

function resolveValue(value: unknown, model: JsonObject): unknown {
  const path = bindingPath(value);
  if (path !== null) {
    return readJsonPointer(model, path);
  }
  if (Array.isArray(value)) {
    return value.map((item) => resolveValue(item, model));
  }
  if (isRecord(value) && !('@call' in value)) {
    const out: Record<string, unknown> = {};
    for (const [key, item] of Object.entries(value)) {
      out[key] = resolveValue(item, model);
    }
    return out;
  }
  return value;
}

function resolveJson(value: unknown, model: JsonObject): JsonValue | undefined {
  const resolved = resolveValue(value, model);
  if (
    resolved === null ||
    typeof resolved === 'string' ||
    typeof resolved === 'number' ||
    typeof resolved === 'boolean' ||
    Array.isArray(resolved) ||
    isRecord(resolved)
  ) {
    return resolved as JsonValue;
  }
  return undefined;
}

function ariaProps(component: A2uiComponent): Record<string, string | boolean | undefined> {
  const access = isRecord(component['@accessibility']) ? component['@accessibility'] : {};
  return {
    'aria-label': typeof access.label === 'string' ? access.label : undefined,
    'aria-description': typeof access.description === 'string' ? access.description : undefined,
    'aria-hidden': access.hidden === true ? true : undefined,
  };
}

interface RenderBudget {
  expandedCount: number;
  exceeded: boolean;
}

function createRenderBudget(): RenderBudget {
  return { expandedCount: 0, exceeded: false };
}

function reserveExpansion(budget: RenderBudget, depth: number): boolean {
  if (depth > A2UI_DEPTH_LIMIT || budget.expandedCount >= A2UI_EXPANSION_LIMIT) {
    budget.exceeded = true;
    return false;
  }
  budget.expandedCount += 1;
  return true;
}

export interface A2uiRendererProps {
  surface: A2uiSurface;
  onAction?: (event: A2uiActionEvent) => void;
  onDataModelChange?: (surfaceId: string, path: string, value: JsonValue) => void;
}

/** Semi Design 白名单 A2UI v1.0 渲染器：所有文本交给 React 转义，不执行卡片里的 HTML、脚本或事件属性。 */
export function A2uiRenderer({ surface, onAction, onDataModelChange }: A2uiRendererProps) {
  const { t } = useTranslation('ai');
  const [editState, setEditState] = useState<{ base: JsonObject; edits: Record<string, JsonValue> }>({
    base: surface.dataModel,
    edits: {},
  });
  const edits = useMemo(
    () => (editState.base === surface.dataModel ? editState.edits : {}),
    [editState, surface.dataModel],
  );
  const dataModel = useMemo(
    () =>
      Object.entries(edits).reduce<JsonObject>(
        (model, [path, value]) => writeJsonPointer(model, path, value),
        surface.dataModel,
      ),
    [edits, surface.dataModel],
  );

  const invalidRoot = useMemo(() => {
    const root = surface.components.root;
    return root ? validateA2uiComponent(root, surface.catalogId) : ['missing root component'];
  }, [surface.components, surface.catalogId]);

  const writeBoundValue = (valueProp: unknown, nextValue: JsonValue) => {
    const path = bindingPath(valueProp);
    if (!path) {
      return;
    }
    setEditState({
      base: surface.dataModel,
      edits: { ...edits, [path]: nextValue },
    });
    onDataModelChange?.(surface.surfaceId, path, nextValue);
  };

  const renderChildren = (component: A2uiComponent, seen: Set<string>, depth: number, budget: RenderBudget): ReactNode => {
    const children = Array.isArray(component.children) ? component.children : [];
    const rendered: ReactNode[] = [];
    for (const id of children) {
      if (budget.exceeded) {
        break;
      }
      if (typeof id === 'string') {
        rendered.push(renderComponent(id, seen, depth, budget));
      }
    }
    return rendered;
  };

  const dispatchAction = (component: A2uiComponent) => {
    if (!isRecord(component.action)) {
      return;
    }
    const event = isRecord(component.action.event) ? component.action.event : null;
    if (event && typeof event.name === 'string') {
      const contextValue = resolveJson(event.context ?? {}, dataModel);
      onAction?.({
        surfaceId: surface.surfaceId,
        name: event.name,
        userMessage: textOf(resolveValue(event.userMessage, dataModel)) || undefined,
        context: isRecord(contextValue) ? (contextValue as Record<string, JsonValue>) : {},
      });
      return;
    }
    const call = isRecord(component.action.functionCall) ? component.action.functionCall : null;
    if (call?.['@call'] === 'openUrl' && isRecord(call.args)) {
      const url = textOf(resolveValue(call.args.url, dataModel));
      if (/^https?:\/\//i.test(url)) {
        window.open(url, '_blank', 'noopener,noreferrer');
      }
    }
  };

  const renderComponent = (id: string, seen: Set<string>, depth: number, budget: RenderBudget): ReactNode => {
    if (!reserveExpansion(budget, depth)) {
      return null;
    }
    if (seen.has(id)) {
      return null;
    }
    const component = surface.components[id];
    if (!component) {
      return (
        <Typography.Text key={id} type="tertiary" size="small">
          {t('a2ui.pending')}
        </Typography.Text>
      );
    }
    const nextSeen = new Set(seen);
    nextSeen.add(id);
    const errors = validateA2uiComponent(component, surface.catalogId);
    if (errors.length > 0) {
      return (
        <Banner
          key={id}
          type="warning"
          fullMode={false}
          closeIcon={null}
          description={t('a2ui.unsafe')}
        />
      );
    }

    const common = ariaProps(component);
    switch (component.component) {
      case 'Card': {
        const child = typeof component.child === 'string' ? renderComponent(component.child, nextSeen, depth + 1, budget) : null;
        return (
          <Card key={id} title={textOf(resolveValue(component.title, dataModel)) || undefined} {...common}>
            {child ?? renderChildren(component, nextSeen, depth + 1, budget)}
          </Card>
        );
      }
      case 'Column':
        return (
          <div key={id} className="flex flex-col gap-3" {...common}>
            {renderChildren(component, nextSeen, depth + 1, budget)}
          </div>
        );
      case 'Row':
        return (
          <div key={id} className="flex flex-wrap items-center gap-3" {...common}>
            {renderChildren(component, nextSeen, depth + 1, budget)}
          </div>
        );
      case 'Text': {
        const text = textOf(resolveValue(component.text, dataModel));
        if (component.variant === 'title') {
          return (
            <Typography.Title key={id} heading={5} style={{ margin: 0 }} {...common}>
              {text}
            </Typography.Title>
          );
        }
        return (
          <Typography.Text key={id} type={component.variant === 'caption' ? 'tertiary' : undefined} {...common}>
            {text}
          </Typography.Text>
        );
      }
      case 'Divider':
        return <Divider key={id} {...common} />;
      case 'Form':
        return (
          <div key={id} className="flex flex-col gap-3" role="form" {...common}>
            {renderChildren(component, nextSeen, depth + 1, budget)}
          </div>
        );
      case 'TextField': {
        const value = textOf(resolveValue(component.value, dataModel));
        return (
          <label key={id} className="flex flex-col gap-1" {...common}>
            <Typography.Text size="small" type="secondary">
              {textOf(resolveValue(component.label, dataModel))}
            </Typography.Text>
            <Input
              value={value}
              placeholder={textOf(resolveValue(component.placeholder, dataModel)) || undefined}
              disabled={component.disabled === true}
              onChange={(next) => writeBoundValue(component.value, next)}
            />
          </label>
        );
      }
      case 'TextArea': {
        const value = textOf(resolveValue(component.value, dataModel));
        return (
          <label key={id} className="flex flex-col gap-1" {...common}>
            <Typography.Text size="small" type="secondary">
              {textOf(resolveValue(component.label, dataModel))}
            </Typography.Text>
            <TextArea
              value={value}
              rows={typeof component.rows === 'number' ? component.rows : 3}
              placeholder={textOf(resolveValue(component.placeholder, dataModel)) || undefined}
              disabled={component.disabled === true}
              onChange={(next) => writeBoundValue(component.value, next)}
            />
          </label>
        );
      }
      case 'Checkbox': {
        return (
          <Checkbox
            key={id}
            checked={resolveValue(component.checked, dataModel) === true}
            disabled={component.disabled === true}
            onChange={(event) => writeBoundValue(component.checked, event.target.checked ?? false)}
            {...common}
          >
            {textOf(resolveValue(component.label, dataModel))}
          </Checkbox>
        );
      }
      case 'Select': {
        const rawOptions = resolveValue(component.options, dataModel);
        const options = Array.isArray(rawOptions)
          ? rawOptions.flatMap((item) => {
              if (!isRecord(item) || typeof item.label !== 'string') return [];
              const value = typeof item.value === 'string' || typeof item.value === 'number' ? item.value : item.label;
              return [{ label: item.label, value }];
            })
          : [];
        // Semi 按严格相等匹配 option value，受控值必须原样保持 string/number，不能字符串化。
        const rawValue = resolveValue(component.value, dataModel);
        const value = typeof rawValue === 'string' || typeof rawValue === 'number' ? rawValue : undefined;
        return (
          <label key={id} className="flex flex-col gap-1" {...common}>
            <Typography.Text size="small" type="secondary">
              {textOf(resolveValue(component.label, dataModel))}
            </Typography.Text>
            <Select
              value={value}
              optionList={options}
              placeholder={textOf(resolveValue(component.placeholder, dataModel)) || undefined}
              disabled={component.disabled === true}
              onChange={(next) =>
                writeBoundValue(component.value, typeof next === 'string' || typeof next === 'number' ? next : '')
              }
            />
          </label>
        );
      }
      case 'Table': {
        const rawColumns = Array.isArray(component.columns) ? component.columns : [];
        const columns: ColumnProps<Record<string, unknown>>[] = rawColumns.flatMap((item) => {
          if (!isRecord(item) || typeof item.title !== 'string' || typeof item.dataIndex !== 'string') return [];
          return [{ title: item.title, dataIndex: item.dataIndex }];
        });
        const rawRows = resolveValue(component.rows, dataModel);
        const rows = Array.isArray(rawRows) ? rawRows.filter(isRecord) : [];
        const rowKey = typeof component.rowKey === 'string' && component.rowKey !== '' ? component.rowKey : 'key';
        if (validateTableRowKeys(rows, rowKey).length > 0) {
          return (
            <Banner
              key={id}
              type="warning"
              fullMode={false}
              closeIcon={null}
              description={t('a2ui.invalidRows')}
            />
          );
        }
        return (
          <Table
            key={id}
            columns={columns}
            dataSource={rows}
            rowKey={rowKey}
            pagination={false}
            size="small"
            empty={textOf(component.emptyText) || t('a2ui.emptyTable')}
            {...common}
          />
        );
      }
      case 'Button': {
        const label = component.text
          ? textOf(resolveValue(component.text, dataModel))
          : typeof component.child === 'string'
            ? renderComponent(component.child, nextSeen, depth + 1, budget)
            : t('a2ui.actionColumn');
        return (
          <Button
            key={id}
            theme={component.variant === 'primary' ? 'solid' : 'light'}
            disabled={component.disabled === true}
            onClick={() => dispatchAction(component)}
            {...common}
          >
            {label}
          </Button>
        );
      }
      default:
        return null;
    }
  };

  if (invalidRoot.length > 0) {
    return (
      <Banner
        type="warning"
        fullMode={false}
        closeIcon={null}
        description={t('a2ui.invalid')}
      />
    );
  }

  const budget = createRenderBudget();
  const content = renderComponent('root', new Set(), 1, budget);
  if (budget.exceeded) {
    return (
      <Banner
        type="warning"
        fullMode={false}
        closeIcon={null}
        description={t('a2ui.tooComplex')}
      />
    );
  }

  return <div className="a2ui-surface flex flex-col gap-3">{content}</div>;
}
