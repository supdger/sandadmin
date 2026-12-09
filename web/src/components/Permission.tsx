import type { ReactNode } from 'react';

import { Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import { useCan } from '@/hooks/useCan';

export interface PermissionProps {
  code: string | string[];
  children: ReactNode;
  /** 无权限时的替代内容；默认隐藏。 */
  fallback?: ReactNode;
}

/** 按钮/操作级权限包装：无权限默认不渲染。 */
export function Permission({ code, children, fallback = null }: PermissionProps) {
  const allowed = useCan(code);
  return allowed ? <>{children}</> : <>{fallback}</>;
}

export interface PermissionBlockProps extends PermissionProps {
  /** 区块无权限时是否显示说明；false 时同样隐藏。 */
  showDenied?: boolean;
}

/** 区块级权限包装：需要解释时展示无权限提示，否则隐藏整块。 */
export function PermissionBlock({ code, children, fallback, showDenied = false }: PermissionBlockProps) {
  const { t } = useTranslation('iam');
  const allowed = useCan(code);
  if (allowed) {
    return <>{children}</>;
  }
  if (fallback !== undefined) {
    return <>{fallback}</>;
  }
  return showDenied ? <Typography.Text type="tertiary">{t('permission.denied')}</Typography.Text> : null;
}
