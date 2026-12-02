import { useMemo } from 'react';

import { Button, Empty, List, Pagination, Skeleton, Tabs, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';

import { env } from '@/config/env';
import {
  getNotifications,
  markAllNotificationsRead,
  markInboxItemRead,
  type NotificationItem,
} from '@/api/v1/notifications';
import { PageHeader } from '@/components/PageHeader';
import { ErrorState } from '@/components/ErrorState';
import { adminErrorMessage } from '@/lib/adminError';
import { formatRelativeTime } from './relativeTime';


function isMockMode(): boolean {
  // 生产剔除会把 enableMocks 从 env 类型和对象里一起移除；这里按运行时是否存在读取。
  const config: unknown = env;
  return (
    typeof config === 'object' &&
    config !== null &&
    'enableMocks' in config &&
    config.enableMocks === true
  );
}

const READ_STORAGE_KEY = 'sandadmin.mock.batch1b.notifications.read';
// 演示种子时间横跨过去和未来；静态 mock 的「全部已读」要覆盖全部种子。
const READ_ALL_SENTINEL = '9999-12-31T23:59:59.000Z';

interface NotificationReadState {
  read_all_time: string | null;
  items: Record<string, string>;
}

function emptyReadState(): NotificationReadState {
  return { read_all_time: null, items: {} };
}

function readStorage(): Storage | null {
  if (typeof window === 'undefined') return null;
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

function isObject(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function readNotificationState(): NotificationReadState {
  const raw = readStorage()?.getItem(READ_STORAGE_KEY);
  if (!raw) return emptyReadState();
  try {
    const parsed = JSON.parse(raw) as unknown;
    if (!isObject(parsed)) return emptyReadState();
    const items = isObject(parsed.items)
      ? Object.fromEntries(
          Object.entries(parsed.items).filter(
            (entry): entry is [string, string] => typeof entry[1] === 'string',
          ),
        )
      : {};
    return {
      read_all_time: typeof parsed.read_all_time === 'string' ? parsed.read_all_time : null,
      items,
    };
  } catch {
    return emptyReadState();
  }
}

function writeNotificationState(state: NotificationReadState): void {
  try {
    readStorage()?.setItem(READ_STORAGE_KEY, JSON.stringify(state));
  } catch {
    // storage 不可用时只影响本次演示的刷新保留，不阻断已读操作。
  }
}

function notificationKey(item: NotificationItem): string {
  return `${item.kind}:${item.id}`;
}

function localReadTime(item: NotificationItem, state: NotificationReadState): string | null {
  const direct = state.items[notificationKey(item)];
  if (direct) return direct;
  if (state.read_all_time && item.create_time <= state.read_all_time) {
    return state.read_all_time;
  }
  return null;
}

function applyLocalReadState(items: NotificationItem[]): NotificationItem[] {
  if (!isMockMode()) return items;
  const state = readNotificationState();
  return items.map((item) => ({
    ...item,
    read_time: item.read_time ?? localReadTime(item, state),
  }));
}

function rememberItemRead(item: NotificationItem): void {
  const state = readNotificationState();
  state.items[notificationKey(item)] = new Date().toISOString();
  writeNotificationState(state);
}

function rememberAllRead(): void {
  const state = readNotificationState();
  state.read_all_time = READ_ALL_SENTINEL;
  writeNotificationState(state);
}

async function markItemRead(item: NotificationItem): Promise<unknown> {
  if (isMockMode()) {
    rememberItemRead(item);
    return { read: true };
  }
  return markInboxItemRead(item);
}

async function markEveryItemRead(): Promise<unknown> {
  if (isMockMode()) {
    rememberAllRead();
    return { read: true };
  }
  return markAllNotificationsRead();
}

function safeNotificationLink(item: NotificationItem): string | null {
  if (!item.link || !item.link.startsWith('/')) return null;
  // 审批/待确认不属于本批可走完的流程；消息只标已读，不跳进办理页。
  if (item.source_code === 'workflow' || item.link.startsWith('/todos')) return null;
  return item.link;
}

const PAGE_SIZE = 20;
const LIST_QUERY_KEY = ['notifications', 'list'] as const;

/**
 * /notifications — full inbox page. Tab and page live in the URL
 * (?tab=unread&page=2); read state changes invalidate every notifications
 * query so the badge, panel and this page stay in sync.
 */
export function NotificationsPage() {
  const { t } = useTranslation('notifications');
  const navigate = useNavigate();
  const [searchParams, setSearchParams] = useSearchParams();
  const queryClient = useQueryClient();

  const unreadOnly = searchParams.get('tab') === 'unread';
  const page = Math.max(1, Number(searchParams.get('page')) || 1);

  const listQuery = useQuery({
    queryKey: [...LIST_QUERY_KEY, unreadOnly, page],
    queryFn: async () => {
      const result = await getNotifications({ unread_only: unreadOnly || undefined, page, page_size: PAGE_SIZE });
      return {
        ...result,
        items: applyLocalReadState(result.items),
      };
    },
  });

  const markAll = useMutation({
    mutationFn: markEveryItemRead,
    onSuccess: () => {
      Toast.success(t('page.markedAll'));
      void queryClient.invalidateQueries({ queryKey: ['notifications'] });
    },
    onError: (e) => Toast.error(adminErrorMessage(e, t('page.markAllFailed'))),
  });

  const setParam = (key: string, value: string | null) => {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev);
        if (value === null) {
          next.delete(key);
        } else {
          next.set(key, value);
        }
        return next;
      },
      { replace: true },
    );
  };

  const handleTabChange = (key: string) => {
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev);
        if (key === 'unread') next.set('tab', 'unread');
        else next.delete('tab');
        next.delete('page');
        return next;
      },
      { replace: true },
    );
  };

  const handlePageChange = (nextPage: number) => {
    setParam('page', nextPage <= 1 ? null : String(nextPage));
    window.scrollTo({ top: 0 });
  };

  const handleOpen = async (item: NotificationItem) => {
    if (!item.read_time) {
      try {
        await markItemRead(item);
        void queryClient.invalidateQueries({ queryKey: ['notifications'] });
      } catch {
        // Read-marking is best-effort; navigation still proceeds.
      }
    }
    const link = safeNotificationLink(item);
    if (link) {
      navigate(link);
    }
  };

  const data = listQuery.data;
  const total = data?.total ?? 0;
  const items = useMemo(() => data?.items ?? [], [data]);
  const isUnreadTab = unreadOnly;

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <Button
            size="small"
            loading={markAll.isPending}
            onClick={() => markAll.mutate()}
          >
            {t('page.markAll')}
          </Button>
        }
      />
      <Tabs
        activeKey={isUnreadTab ? 'unread' : 'all'}
        onChange={handleTabChange}
        type="button"
      >
        <Tabs.TabPane itemKey="all" tab={t('page.tabAll')} />
        <Tabs.TabPane itemKey="unread" tab={t('page.tabUnread')} />
      </Tabs>

      {listQuery.isPending ? (
        <Skeleton loading placeholder={<Skeleton.Paragraph rows={6} />}>
          <div />
        </Skeleton>
      ) : listQuery.isError ? (
        <ErrorState
          kind="error"
          error={listQuery.error}
          onRetry={() => void listQuery.refetch()}
          showHome={false}
        />
      ) : items.length === 0 ? (
        <Empty
          title={isUnreadTab ? t('page.emptyUnread') : t('page.empty')}
          description={isUnreadTab ? t('page.emptyUnreadDesc') : t('page.emptyDesc')}
        />
      ) : (
        <>
          <List
            className="rounded-lg border"
            style={{ borderColor: 'var(--semi-color-border)' }}
            dataSource={items}
            renderItem={(item) => {
              const unread = !item.read_time;
              return (
                <List.Item
                  key={`${item.kind}-${item.id}`}
                  style={{ cursor: safeNotificationLink(item) || unread ? 'pointer' : 'default' }}
                  onClick={() => void handleOpen(item)}
                  extra={
                    <Typography.Text type="tertiary" size="small">
                      {formatRelativeTime(t, item.create_time)}
                    </Typography.Text>
                  }
                >
                  <div className="flex items-start gap-3">
                    <span
                      className="mt-2 inline-block h-2 w-2 shrink-0 rounded-full"
                      style={{
                        backgroundColor: unread ? 'var(--semi-color-primary)' : 'transparent',
                      }}
                      aria-hidden
                    />
                    <div className="min-w-0 flex-1">
                      <div className="flex items-center gap-2">
                        {item.kind === 'announcement' ? (
                          <Tag size="small" color="orange">
                            {t('page.announcementTag')}
                          </Tag>
                        ) : null}
                        <Typography.Text strong={unread} ellipsis={{ showTooltip: true }}>
                          {item.title ?? item.text}
                        </Typography.Text>
                      </div>
                      {item.title && item.text !== item.title ? (
                        <Typography.Text type="secondary" size="small" ellipsis={{ showTooltip: true }}>
                          {item.text}
                        </Typography.Text>
                      ) : null}
                    </div>
                  </div>
                </List.Item>
              );
            }}
          />
          {total > PAGE_SIZE ? (
            <Pagination
              currentPage={page}
              pageSize={PAGE_SIZE}
              total={total}
              onPageChange={handlePageChange}
            />
          ) : null}
        </>
      )}
    </div>
  );
}
