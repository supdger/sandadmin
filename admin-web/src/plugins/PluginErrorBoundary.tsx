import { Component, type ReactNode } from 'react';

import { Button, Card, Space, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

export interface PluginErrorBoundaryProps {
  children: ReactNode;
  /** 这些值变化时自动清除上次错误（如切换插件或装配代次）。 */
  resetKeys?: readonly unknown[];
}

export interface PluginErrorFallbackProps {
  onRetry?: () => void;
}

export function PluginErrorFallback({ onRetry }: PluginErrorFallbackProps) {
  const { t } = useTranslation();
  return (
    <Card>
      <Space vertical align="start" spacing="medium">
        <Typography.Title heading={5} type="danger">
          {t('errors.generic.title')}
        </Typography.Title>
        <Typography.Text type="secondary">{t('errors.generic.description')}</Typography.Text>
        {onRetry ? (
          <Button theme="solid" onClick={onRetry}>
            {t('actions.retry')}
          </Button>
        ) : null}
      </Space>
    </Card>
  );
}

interface PluginErrorBoundaryState {
  error: Error | null;
}

function sameKeys(a: readonly unknown[] = [], b: readonly unknown[] = []): boolean {
  return a.length === b.length && a.every((value, index) => Object.is(value, b[index]));
}

/** 单个插件的隔离错误边界：插件异常只替换自己的区域，不拖垮宿主后台。 */
export class PluginErrorBoundary extends Component<
  PluginErrorBoundaryProps,
  PluginErrorBoundaryState
> {
  override state: PluginErrorBoundaryState = { error: null };

  static getDerivedStateFromError(error: Error): PluginErrorBoundaryState {
    return { error };
  }

  override componentDidUpdate(previousProps: PluginErrorBoundaryProps): void {
    if (this.state.error && !sameKeys(previousProps.resetKeys, this.props.resetKeys)) {
      this.setState({ error: null });
    }
  }

  override componentDidCatch(): void {
    // 错误卡已面向使用者展示；详细堆栈仍保留在浏览器控制台，不写入敏感日志。
  }

  private readonly handleRetry = (): void => {
    this.setState({ error: null });
  };

  override render(): ReactNode {
    if (!this.state.error) {
      return this.props.children;
    }

    return <PluginErrorFallback onRetry={this.handleRetry} />;
  }
}
