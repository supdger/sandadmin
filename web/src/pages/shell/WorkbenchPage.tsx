import { useMemo } from 'react';

import { useQuery } from '@tanstack/react-query';
import { useNavigate } from 'react-router';
import { useTranslation } from 'react-i18next';
import { Button, Card, Skeleton, Typography } from '@douyinfe/semi-ui';

import { listUsers, type User } from '@/api/v1/users';
import { listInstalledPlugins } from '@/api/v1/plugins';
import { listRecycleItems } from '@/api/v1/recycle';
import { getSummaryCards } from '@/api/v1/dashboard';
import { PageHeader } from '@/components/PageHeader';
import { PATH_SYSTEM_RECYCLE, PATH_SYSTEM_USER } from '@/routes/paths';
import { ActivityFeed } from './workbench/ActivityFeed';

interface SummaryCard {
  key: 'users' | 'online' | 'plugins' | 'service';
  title: string;
  value: string;
  hint: string;
}

interface Reminder {
  key: string;
  title: string;
  description: string;
  action: string;
  link: string;
}

const CARD_STYLE = { minHeight: 148 } as const;

function sameDay(left: string, right: string): boolean {
  return new Date(left).toDateString() === new Date(right).toDateString();
}

/** 用模拟账号的最近进入时间推导在线人数：与最近一次进入同一天的人数。 */
function deriveOnlineCount(users: User[]): number {
  const times = users
    .map((user) => user.last_login_time)
    .filter((value): value is string => Boolean(value))
    .sort((a, b) => Date.parse(b) - Date.parse(a));
  const latest = times[0];
  if (!latest) return 0;
  return users.filter((user) => user.last_login_time && sameDay(user.last_login_time, latest)).length;
}

/** 企业 IT 系统工作台：汇总数字是本套后台 mock 状态推导，不展示律所服务开关。 */
export function WorkbenchPage() {
  const { t } = useTranslation('workbench');
  const navigate = useNavigate();
  const usersQuery = useQuery({
    queryKey: ['v1', 'workbench-users'],
    queryFn: () => listUsers({ page: 1, page_size: 100 }),
  });
  const pluginsQuery = useQuery({
    queryKey: ['v1', 'workbench-plugins'],
    queryFn: listInstalledPlugins,
  });
  const recycleQuery = useQuery({
    queryKey: ['v1', 'workbench-recycle'],
    queryFn: () => listRecycleItems({ page: 1, page_size: 1 }),
  });
  const dashboardQuery = useQuery({
    queryKey: ['v1', 'workbench-service-summary'],
    queryFn: getSummaryCards,
  });

  const users = usersQuery.data?.items ?? [];
  const enabledUsers = users.filter((user) => user.status === 'enabled');
  const enabledUserCount = enabledUsers.length;
  const disabledUserCount = users.length - enabledUserCount;
  const onlineUserCount = deriveOnlineCount(enabledUsers);
  const unboundMfaCount = enabledUsers.filter((user) => !(user.mfa_enabled ?? user.is_admin)).length;
  const pluginCount = pluginsQuery.data?.items.length ?? 0;
  const recycleCount = recycleQuery.data?.total ?? 0;
  const usersFailed = usersQuery.isError || usersQuery.isPaused;
  const pluginsFailed = pluginsQuery.isError || pluginsQuery.isPaused;
  const recycleFailed = recycleQuery.isError || recycleQuery.isPaused;
  const serviceFailed = dashboardQuery.isError || dashboardQuery.isPaused;
  const serviceSummary = dashboardQuery.data?.service_summary;
  const serviceNormal = serviceSummary?.state === 'normal';
  const serviceNames = (serviceSummary?.rows ?? [])
    .map((row) => t(`enterprise.serviceRows.${row.key}`))
    .join('、');
  const serviceHint = serviceSummary && serviceNames
    ? t('enterprise.cards.serviceStateHint', { services: serviceNames })
    : t('enterprise.cards.serviceStateMissing');

  const cards = useMemo<SummaryCard[]>(
    () => [
      {
        key: 'users',
        title: t('enterprise.cards.enabledUsers'),
        value: `${enabledUserCount} ${t('enterprise.cards.peopleUnit')}`,
        hint: t('enterprise.cards.enabledUsersHint'),
      },
      {
        key: 'online',
        title: t('enterprise.cards.onlineUsers'),
        value: `${onlineUserCount} ${t('enterprise.cards.peopleUnit')}`,
        hint: t('enterprise.cards.onlineUsersHint'),
      },
      {
        key: 'plugins',
        title: t('enterprise.cards.enabledPlugins'),
        value: `${pluginCount} ${t('enterprise.cards.pluginUnit')}`,
        hint: t('enterprise.cards.enabledPluginsHint'),
      },
      {
        key: 'service',
        title: t('enterprise.cards.serviceState'),
        value: serviceNormal ? t('enterprise.cards.normal') : t('enterprise.cards.attention'),
        hint: serviceHint,
      },
    ],
    [enabledUserCount, onlineUserCount, pluginCount, serviceHint, serviceNormal, t],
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
    if (disabledUserCount > 0) {
      items.push({
        key: 'disabled-users',
        title: t('enterprise.reminders.disabledUsers.title'),
        description: t('enterprise.reminders.disabledUsers.description'),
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
    return items;
  }, [disabledUserCount, recycleCount, t, unboundMfaCount]);

  const renderCardValue = (card: SummaryCard) => {
    const failed =
      (card.key === 'users' || card.key === 'online') ? usersFailed :
      card.key === 'plugins' ? pluginsFailed :
      card.key === 'service' ? serviceFailed :
      false;
    const loading =
      (card.key === 'users' || card.key === 'online') ? usersQuery.isPending && !usersQuery.isPaused :
      card.key === 'plugins' ? pluginsQuery.isPending && !pluginsQuery.isPaused :
      card.key === 'service' ? dashboardQuery.isPending && !dashboardQuery.isPaused :
      false;
    if (failed) {
      // 失败时在卡片原位说明并给重试，不把汇总渲染成误导性的 0。
      const retry =
        card.key === 'plugins' ? pluginsQuery.refetch :
        card.key === 'service' ? dashboardQuery.refetch :
        usersQuery.refetch;
      return (
        <div className="flex flex-col items-start gap-2">
          <Typography.Text type="danger" size="small">
            {card.key === 'plugins'
              ? t('enterprise.loadFailed.plugins')
              : card.key === 'service'
                ? t('enterprise.loadFailed.service')
                : t('enterprise.loadFailed.users')}
          </Typography.Text>
          <Button size="small" onClick={() => void retry()}>
            {t('common:actions.retry')}
          </Button>
        </div>
      );
    }
    if (loading) return <Skeleton.Title style={{ width: 90 }} />;
    return (
      <Typography.Title heading={3} style={{ margin: 0, textAlign: 'right' }}>
        {card.value}
      </Typography.Title>
    );
  };

  return (
    <div className="flex flex-col gap-5">
      <PageHeader
        title={t('enterprise.title')}
        subtitle={t('enterprise.subtitle')}
        extra={
          <Button theme="solid" type="primary" onClick={() => navigate(`${PATH_SYSTEM_USER}?create=1`)}>
            {t('enterprise.createAccount')}
          </Button>
        }
      />

      <div className="grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4">
        {cards.map((card) => (
          <Card key={card.key} style={CARD_STYLE}>
            <div className="flex h-full min-h-[100px] flex-col justify-between gap-3">
              <Typography.Text type="secondary">{card.title}</Typography.Text>
              {renderCardValue(card)}
              <Typography.Text type="tertiary" size="small">
                {card.hint}
              </Typography.Text>
            </div>
          </Card>
        ))}
      </div>

      <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_360px]">
        <Card title={t('enterprise.remindersTitle')}>
          <div className="flex min-h-[280px] flex-col divide-y divide-[var(--semi-color-border)]">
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
            {reminders.length === 0 && !usersFailed && !recycleFailed ? (
              <div className="flex flex-1 flex-col items-center justify-center gap-1 py-12 text-center">
                <Typography.Text strong>{t('enterprise.noReminder')}</Typography.Text>
                <Typography.Text type="secondary" size="small">
                  {t('enterprise.noReminderHint')}
                </Typography.Text>
              </div>
            ) : (
              reminders.map((item) => (
                <div key={item.key} className="flex items-center justify-between gap-4 py-3 first:pt-0 last:pb-0">
                  <div className="min-w-0 flex-1">
                    <Typography.Text strong>{item.title}</Typography.Text>
                    <div>
                      <Typography.Text type="secondary" size="small" className="whitespace-normal break-words">
                        {item.description}
                      </Typography.Text>
                    </div>
                  </div>
                  <Button type="primary" theme="borderless" className="shrink-0" onClick={() => navigate(item.link)}>
                    {item.action}
                  </Button>
                </div>
              ))
            )}
          </div>
        </Card>

        <ActivityFeed />
      </div>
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
      <div className="min-w-0 flex-1">
        <Typography.Text strong type="danger">{title}</Typography.Text>
        <div>
          <Typography.Text type="secondary" size="small" className="whitespace-normal break-words">
            {description}
          </Typography.Text>
        </div>
      </div>
      <Button size="small" className="shrink-0" onClick={onRetry}>
        {action}
      </Button>
    </div>
  );
}
