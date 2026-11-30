import { useMemo } from 'react';

import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import { useTranslation } from 'react-i18next';
import { Button, Card, Skeleton, Typography } from '@douyinfe/semi-ui';

import { listUsers } from '@/api/v1/users';
import { listRecycleItems } from '@/api/v1/recycle';
import { PageHeader } from '@/components/PageHeader';
import { PATH_SYSTEM_PARAMS, PATH_SYSTEM_RECYCLE, PATH_SYSTEM_USER } from '@/routes/paths';

interface SummaryCard {
  key: string;
  title: string;
  value: string;
}

interface Reminder {
  key: string;
  title: string;
  description: string;
  action: string;
  link: string;
}

const CARD_STYLE = { minHeight: 132 } as const;

/** 企业 IT 系统工作台：汇总数字是 mock 的本套后台状态，不展示律所服务开关。 */
export function WorkbenchPage() {
  const { t } = useTranslation('workbench');
  const navigate = useNavigate();
  const usersQuery = useQuery({
    queryKey: ['v1', 'workbench-users'],
    queryFn: () => listUsers({ page: 1, page_size: 100, status: 'enabled' }),
  });
  const recycleQuery = useQuery({
    queryKey: ['v1', 'workbench-recycle'],
    queryFn: listRecycleItems,
  });

  // 离线暂停的查询 isPending 也是 true，但那是停住不是在加载；
  // 算加载要去掉 paused，否则失败说明永远被骨架屏挡住。
  const loading =
    (usersQuery.isPending && !usersQuery.isPaused) ||
    (recycleQuery.isPending && !recycleQuery.isPaused);
  const usersFailed = usersQuery.isError || usersQuery.isPaused;
  const recycleFailed = recycleQuery.isError || recycleQuery.isPaused;
  const enabledUsers = usersQuery.data?.items ?? [];
  const enabledUserCount = usersQuery.data?.total ?? 0;
  const unboundMfaCount = enabledUsers.filter((user) => !(user.mfa_enabled ?? user.is_admin)).length;
  const recycleCount = recycleQuery.data?.items.length ?? 0;

  const cards = useMemo<SummaryCard[]>(
    () => [
      {
        key: 'enabled-users',
        title: t('enterprise.cards.enabledUsers'),
        value: `${enabledUserCount} ${t('enterprise.cards.peopleUnit')}`,
      },
      {
        key: 'online-users',
        title: t('enterprise.cards.onlineUsers'),
        value: `2 ${t('enterprise.cards.peopleUnit')}`,
      },
      {
        key: 'enabled-plugins',
        title: t('enterprise.cards.enabledPlugins'),
        value: `1 ${t('enterprise.cards.pluginUnit')}`,
      },
      {
        key: 'service-state',
        title: t('enterprise.cards.serviceState'),
        value: t('enterprise.cards.normal'),
      },
    ],
    [enabledUserCount, t],
  );

  const reminders = useMemo<Reminder[]>(() => {
    const items: Reminder[] = [];
    if (unboundMfaCount > 0) {
      items.push({
        key: 'mfa',
        title: t('enterprise.reminders.mfa.title'),
        description: t('enterprise.reminders.mfa.description'),
        action: t('enterprise.handle'),
        link: PATH_SYSTEM_USER,
      });
    }
    if (recycleCount > 0) {
      items.push({
        key: 'recycle',
        title: t('enterprise.reminders.recycle.title'),
        description: t('enterprise.reminders.recycle.description'),
        action: t('enterprise.handle'),
        link: PATH_SYSTEM_RECYCLE,
      });
    }
    items.push({
      key: 'params',
      title: t('enterprise.reminders.params.title'),
      description: t('enterprise.reminders.params.description'),
      action: t('enterprise.handle'),
      link: PATH_SYSTEM_PARAMS,
    });
    return items;
  }, [recycleCount, t, unboundMfaCount]);

  return (
    <div className="flex flex-col gap-5">
      <PageHeader
        title={t('enterprise.title')}
        subtitle={t('enterprise.subtitle')}
        extra={
          <Button theme="solid" onClick={() => navigate(`${PATH_SYSTEM_USER}?create=1`)}>
            {t('enterprise.createAccount')}
          </Button>
        }
      />

      <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
        {cards.map((card) => (
          <Card key={card.key} style={CARD_STYLE}>
            <div className="flex h-full min-h-[84px] flex-col justify-between gap-4">
              <Typography.Text type="secondary">{card.title}</Typography.Text>
              {card.key === 'enabled-users' && usersFailed ? (
                // 失败时在卡片原位说明并给重试，不把账号数渲染成误导性的 0 人。
                <div className="flex flex-col items-start gap-2">
                  <Typography.Text type="danger" size="small">
                    {t('enterprise.loadFailed.users')}
                  </Typography.Text>
                  <Button size="small" onClick={() => void usersQuery.refetch()}>
                    {t('common:actions.retry')}
                  </Button>
                </div>
              ) : loading ? (
                <Skeleton.Title style={{ width: 90 }} />
              ) : (
                <Typography.Title heading={3} style={{ margin: 0, textAlign: 'right' }}>
                  {card.value}
                </Typography.Title>
              )}
            </div>
          </Card>
        ))}
      </div>

      <Card title={t('enterprise.remindersTitle')}>
        <div className="flex flex-col divide-y divide-[var(--semi-color-border)]">
          {usersFailed ? (
            <ReminderFailure
              title={t('enterprise.loadFailed.users')}
              description={t('enterprise.loadFailed.usersHint')}
              action={t('common:actions.retry')}
              onRetry={() => void usersQuery.refetch()}
            />
          ) : null}
          {recycleFailed ? (
            <ReminderFailure
              title={t('enterprise.loadFailed.recycle')}
              description={t('enterprise.loadFailed.recycleHint')}
              action={t('common:actions.retry')}
              onRetry={() => void recycleQuery.refetch()}
            />
          ) : null}
          {reminders.map((item) => (
            <div key={item.key} className="flex items-center justify-between gap-4 py-3 first:pt-0 last:pb-0">
              <div className="min-w-0">
                <Typography.Text strong>{item.title}</Typography.Text>
                <div>
                  <Typography.Text type="secondary" size="small">{item.description}</Typography.Text>
                </div>
              </div>
              <Button type="primary" theme="borderless" onClick={() => navigate(item.link)}>
                {item.action}
              </Button>
            </div>
          ))}
        </div>
      </Card>
    </div>
  );
}

/** 提醒区原位失败行：白话说明 + 重试，不假装没有提醒。 */
function ReminderFailure({
  title,
  description,
  action,
  onRetry,
}: {
  title: string;
  description: string;
  action: string;
  onRetry: () => void;
}) {
  return (
    <div className="flex items-center justify-between gap-4 py-3 first:pt-0 last:pb-0">
      <div className="min-w-0">
        <Typography.Text strong type="danger">{title}</Typography.Text>
        <div>
          <Typography.Text type="secondary" size="small">{description}</Typography.Text>
        </div>
      </div>
      <Button size="small" onClick={onRetry}>
        {action}
      </Button>
    </div>
  );
}
