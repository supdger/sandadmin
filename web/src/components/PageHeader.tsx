import type { ReactNode } from 'react';

import { Typography } from '@douyinfe/semi-ui';

export interface PageHeaderProps {
  title: ReactNode;
  subtitle?: ReactNode;
  extra?: ReactNode;
}

export function PageHeader({ title, subtitle, extra }: PageHeaderProps) {
  return (
    <div className="flex flex-wrap items-start justify-between gap-3">
      <div className="flex min-w-0 flex-1 items-baseline">
        <Typography.Title heading={4} className="shrink-0" style={{ margin: 0 }}>
          {title}
        </Typography.Title>
        {subtitle ? (
          <>
            <Typography.Text type="secondary" className="shrink-0 px-1">
              {' — '}
            </Typography.Text>
            <span className="min-w-0 flex-1">
              <Typography.Text type="secondary" ellipsis={{ showTooltip: true }}>
                {subtitle}
              </Typography.Text>
            </span>
          </>
        ) : null}
      </div>
      {extra ? <div className="flex items-center gap-2">{extra}</div> : null}
    </div>
  );
}
