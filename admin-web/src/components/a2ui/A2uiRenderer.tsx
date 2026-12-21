import { Component, type ReactNode } from 'react';

import { Button, Card, Divider, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import { readModelPath } from './surface';
import type { A2uiActionDispatch, A2uiComponent, A2uiSurface } from './types';

const MAX_RENDER_DEPTH = 8;

export interface A2uiRendererProps {
  surface: A2uiSurface;
  onAction?: (event: A2uiActionDispatch) => void;
}

function flexJustify(value: string | undefined): string {
  const mapping: Record<string, string> = {
    start: 'flex-start',
    center: 'center',
    end: 'flex-end',
    spaceBetween: 'space-between',
    spaceAround: 'space-around',
    spaceEvenly: 'space-evenly',
    stretch: 'stretch',
  };
  return mapping[value ?? ''] ?? 'flex-start';
}

function flexAlign(value: string | undefined): string {
  const mapping: Record<string, string> = {
    start: 'flex-start',
    center: 'center',
    end: 'flex-end',
    stretch: 'stretch',
  };
  return mapping[value ?? ''] ?? 'stretch';
}

class A2uiErrorBoundary extends Component<{ children: ReactNode; fallback: ReactNode }, { hasError: boolean }> {
  override state = { hasError: false };

  static getDerivedStateFromError(): { hasError: boolean } {
    return { hasError: true };
  }

  override render(): ReactNode {
    return this.state.hasError ? this.props.fallback : this.props.children;
  }
}

function A2uiSurfaceView({ surface, onAction }: A2uiRendererProps) {
  const renderComponent = (id: string, depth: number, visiting: Set<string>, keyPrefix = id): ReactNode => {
    if (depth > MAX_RENDER_DEPTH || visiting.has(id)) {
      return null;
    }
    const component = surface.components[id];
    if (!component) {
      return null;
    }
    const nextVisiting = new Set(visiting);
    nextVisiting.add(id);
    const style = { flexGrow: component.weight, minWidth: 0 };
    const child = component.child ? renderComponent(component.child, depth + 1, nextVisiting) : null;
    const renderChildren = (children: A2uiComponent['children']) => {
      if (Array.isArray(children)) {
        return children.map((childId) => (
          <div key={`${keyPrefix}-${childId}`} style={{ minWidth: 0 }}>
            {renderComponent(childId, depth + 1, nextVisiting)}
          </div>
        ));
      }
      if (children) {
        const value = readModelPath(surface.dataModel, children.path);
        if (!Array.isArray(value) || value.length === 0) {
          return null;
        }
        return value.map((_item, index) => (
          <div key={`${keyPrefix}-${children.componentId}-${index}`} style={{ minWidth: 0 }}>
            {renderComponent(children.componentId, depth + 1, nextVisiting)}
          </div>
        ));
      }
      return null;
    };

    if (component.component === 'Card') {
      return (
        <Card key={keyPrefix} style={style} bodyStyle={{ padding: 12 }} shadows="hover">
          {child}
        </Card>
      );
    }
    if (component.component === 'Column' || component.component === 'Row' || component.component === 'List') {
      const horizontal = component.component === 'Row' || (component.component === 'List' && component.direction === 'horizontal');
      return (
        <div
          key={keyPrefix}
          style={{
            ...style,
            display: 'flex',
            flexDirection: horizontal ? 'row' : 'column',
            justifyContent: flexJustify(component.justify),
            alignItems: flexAlign(component.align),
            gap: 8,
            flexWrap: horizontal ? 'wrap' : undefined,
          }}
        >
          {renderChildren(component.children)}
        </div>
      );
    }
    if (component.component === 'Text') {
      return (
        <Typography.Text key={keyPrefix} style={{ ...style, whiteSpace: 'pre-wrap' }} type={component.variant === 'caption' ? 'tertiary' : undefined} size={component.variant === 'caption' ? 'small' : undefined}>
          {component.text}
        </Typography.Text>
      );
    }
    if (component.component === 'Divider') {
      return <Divider key={keyPrefix} layout={component.axis === 'vertical' ? 'vertical' : 'horizontal'} style={style} />;
    }
    if (component.component === 'Button') {
      const primary = component.variant === 'primary';
      const borderless = component.variant === 'borderless';
      return (
        <Button
          key={keyPrefix}
          style={style}
          type={primary ? 'primary' : 'tertiary'}
          theme={borderless ? 'borderless' : primary ? 'solid' : 'light'}
          onClick={() => {
            if (component.action) {
              onAction?.({ ...component.action.event, surfaceId: surface.surfaceId });
            }
          }}
        >
          {child}
        </Button>
      );
    }
    return null;
  };

  if (!surface.rootId) {
    return null;
  }
  return <div className="a2ui-surface min-w-0">{renderComponent(surface.rootId, 1, new Set())}</div>;
}

/** A2UI v1.0 白名单渲染器；输入必须先经 validateA2uiEnvelope 校验。 */
export function A2uiRenderer({ surface, onAction }: A2uiRendererProps) {
  const { t } = useTranslation('ai');

  if (!surface.rootId) {
    return <Typography.Text type="tertiary">{t('a2ui.empty')}</Typography.Text>;
  }

  return (
    <A2uiErrorBoundary key={surface.surfaceId} fallback={<Typography.Text type="danger">{t('a2ui.renderFailed')}</Typography.Text>}>
      <A2uiSurfaceView surface={surface} onAction={onAction} />
    </A2uiErrorBoundary>
  );
}
