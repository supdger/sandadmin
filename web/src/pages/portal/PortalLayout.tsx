import type { JSX, ReactNode } from 'react';

import { Card, Typography } from '@douyinfe/semi-ui';
import { IconSemiLogo } from '@douyinfe/semi-icons';

interface PortalLayoutProps {
  title: string;
  description?: string;
  children: ReactNode;
}

export function PortalLayout({ title, description, children }: PortalLayoutProps): JSX.Element {
  return (
    <div className="min-h-screen bg-slate-50 px-4 py-10">
      <div className="mx-auto flex max-w-md flex-col gap-5">
        <div className="flex items-center justify-center gap-2">
          <IconSemiLogo size="extra-large" />
          <Typography.Title heading={3} style={{ margin: 0 }}>
            SandIAM 用户门户
          </Typography.Title>
        </div>
        <Card shadows="hover" bodyStyle={{ padding: 28 }}>
          <div className="mb-6">
            <Typography.Title heading={4} style={{ marginBottom: 8 }}>
              {title}
            </Typography.Title>
            {description ? (
              <Typography.Text type="secondary">{description}</Typography.Text>
            ) : null}
          </div>
          {children}
        </Card>
      </div>
    </div>
  );
}
