import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Button, Card, Skeleton, Tag, Typography } from '@douyinfe/semi-ui';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';

import { getServiceMonitor, type ServiceState } from '@/api/v1/serviceMonitor';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { isAdminForbidden } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';

const QUERY_KEY = ['v1', 'service-monitor'] as const;

// Semi 语义色在深浅主题下自动适配，不写死色值。
const STATE_COLORS: Record<ServiceState, TagColor> = {
  normal: 'green',
  warning: 'yellow',
  danger: 'red',
};

export function ServiceMonitorPage() {
  const { t } = useTranslation('serviceMonitor');
  const query = useQuery({ queryKey: QUERY_KEY, queryFn: getServiceMonitor });
  const items = query.data?.items ?? [];

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <Button loading={query.isRefetching} onClick={() => void query.refetch()}>
            {t('refresh')}
          </Button>
        }
      />
      {query.isError || query.isPaused ? (
        <ErrorState kind={isAdminForbidden(query.error) ? '403' : 'error'} error={query.error} paused={query.isPaused} onRetry={() => void query.refetch()} showHome={false} />
      ) : query.isPending ? (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
          {[0, 1, 2, 3].map((i) => (
            <Card key={i}>
              <Skeleton loading placeholder={<Skeleton.Paragraph rows={3} />}>
                <div />
              </Skeleton>
            </Card>
          ))}
        </div>
      ) : items.length === 0 ? (
        <Empty title={t('empty')} description={t('emptyDesc')} />
      ) : (
        <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
          {items.map((item) => (
            <Card key={item.key}>
              <div className="flex flex-col gap-3">
                <div className="flex items-center justify-between gap-2">
                  <Typography.Text strong>{t(`services.${item.key}`)}</Typography.Text>
                  <Tag color={STATE_COLORS[item.state]}>{t(`states.${item.state}`)}</Tag>
                </div>
                <Typography.Text>{item.summary}</Typography.Text>
                <div>
                  <Typography.Text type="secondary" size="small">
                    {t('suggestionLabel')}
                  </Typography.Text>
                  <div>
                    <Typography.Text size="small">{item.suggestion}</Typography.Text>
                  </div>
                </div>
                <Typography.Text type="tertiary" size="small">
                  {t('checkedAt', { time: formatDateTime(item.checked_time) })}
                </Typography.Text>
              </div>
            </Card>
          ))}
        </div>
      )}
    </div>
  );
}
