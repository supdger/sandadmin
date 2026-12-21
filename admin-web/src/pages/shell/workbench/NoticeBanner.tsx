import { Button, Card, Tag, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';

import { getWorkbenchNotices, type DashboardNotice } from '@/api/v1/dashboard';
import { isNetworkFailure } from '@/lib/networkFailure';
import { PATH_SYSTEM_AI_PROVIDERS } from '@/routes/paths';
import { listOrEmpty } from './listOrEmpty';
import { LoadError } from './LoadError';

const NOTICES_QUERY_KEY = ['dashboard', 'notices'] as const;

function noticeText(t: (key: string, options?: Record<string, unknown>) => string, notice: DashboardNotice): string {
  const params = notice.params ?? {};
  switch (notice.text_key) {
    case 'pluginUpgrade':
      return t('notices.pluginUpgrade', { count: params.count ?? 0 });
    case 'aiProviderMissing':
      return t('notices.aiProviderMissing');
    default:
      return notice.text_key;
  }
}

function actionLabel(t: (key: string) => string, notice: DashboardNotice): string {
  if (!notice.action) {
    return '';
  }
  switch (notice.action.label_key) {
    case 'goUpgrade':
      return t('notices.actions.goUpgrade');
    case 'goConnect':
      return t('notices.actions.goConnect');
    default:
      return notice.action.label_key;
  }
}

/**
 * Workbench notice strip: only the first (highest priority) notice shows as
 * a banner. 服务端还没有关闭提示接口，这里不放假动作按钮。
 */
export function NoticeBanner() {
  const { t } = useTranslation('workbench');
  const navigate = useNavigate();
  const notices = useQuery({ queryKey: NOTICES_QUERY_KEY, queryFn: getWorkbenchNotices });
  if (notices.isPaused || isNetworkFailure(notices.error)) {
    return null;
  }
  if (notices.isError) {
    return (
      <Card>
        <LoadError error={notices.error} paused={notices.isPaused} onRetry={() => void notices.refetch()} />
      </Card>
    );
  }
  if (notices.isPending || !notices.data) {
    return null;
  }
  const visible = listOrEmpty(notices.data.items);
  if (visible.length === 0) {
    return null;
  }
  const first = visible[0];
  const rest = visible.length - 1;
  const action = first.action;

  return (
    <Card
      style={{
        borderColor:
          first.level === 'warning'
            ? 'var(--semi-color-warning)'
            : 'var(--semi-color-border)',
      }}
    >
      <div className="flex flex-wrap items-center gap-3">
        <Tag color={first.level === 'warning' ? 'orange' : 'blue'} size="small">
          {first.level === 'warning' ? '!' : 'i'}
        </Tag>
        <Typography.Text strong={first.level === 'warning'}>
          {noticeText(t, first)}
        </Typography.Text>
        {action ? (
          <Button
            size="small"
            onClick={() =>
              navigate(first.text_key === 'aiProviderMissing' ? PATH_SYSTEM_AI_PROVIDERS : action.link)
            }
          >
            {actionLabel(t, first)}
          </Button>
        ) : null}
        {rest > 0 ? (
          <Typography.Text type="tertiary" size="small">
            {t('notices.more', { count: rest })}
          </Typography.Text>
        ) : null}
      </div>
    </Card>
  );
}
