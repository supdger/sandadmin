import { adminGet, adminPost, type AdminQuery } from '@/lib/adminClient';
import { markAnnouncementRead } from './announcements';
import type { Id, Page } from './types';

/**
 * GET /notifications item. `kind=notification` is a direct message
 * (`id` = notification id); `kind=announcement` is a published announcement
 * shown in the inbox (`announcement_id` carries the announcement id, `link`
 * is always null — clicking opens the announcement body instead).
 */
export interface NotificationItem {
  id: Id;
  kind: 'notification' | 'announcement';
  source_code: string | null;
  text: string;
  title: string | null;
  announcement_id: Id | null;
  link: string | null;
  read_time: string | null;
  create_time: string;
}

export type PageNotification = Page<NotificationItem>;

/** 通知链接只允许站内绝对路径，防止浏览器把反斜杠归一化成跳出站外。 */
export function notificationLinkTarget(link: string | null): string | null {
  if (link === null) {
    return null;
  }
  const target = link.trim();
  if (!target.startsWith('/') || target.startsWith('//') || target.includes('\\') || /%5c/i.test(target)) {
    return null;
  }
  return target;
}

export interface CursorNotificationPage {
  items: NotificationItem[];
  next_cursor: string | null;
  has_more: boolean;
}

/** GET /me/announcements/popup item — important unread announcement popup. */
export interface AnnouncementPopupItem {
  id: Id;
  title: string;
  /** 服务端白名单清洗后的富文本；渲染前仍须过 sanitizeAnnouncementHtml。 */
  content: string;
  level: 'important';
  published_time: string;
  expire_time: string | null;
}

export interface AnnouncementPopupList {
  items: AnnouncementPopupItem[];
}

export interface NotificationQuery extends AdminQuery {
  unread_only?: boolean;
  page?: number;
  page_size?: number;
  pagination?: 'cursor' | 'offset';
  limit?: number;
  cursor?: string;
}

export function getNotifications(query: NotificationQuery = {}): Promise<PageNotification> {
  return adminGet<PageNotification>('/notifications', { query });
}

export function getNotificationsCursor(query: NotificationQuery = {}): Promise<CursorNotificationPage> {
  return adminGet<CursorNotificationPage>('/notifications', { query: { ...query, pagination: 'cursor' } });
}

export function getUnreadCount(): Promise<{ count: number }> {
  return adminGet<{ count: number }>('/notifications/unread-count');
}

export function markNotificationRead(notificationId: Id): Promise<unknown> {
  return adminPost(`/notifications/${encodeURIComponent(notificationId)}/read`);
}

export function markAllNotificationsRead(): Promise<unknown> {
  return adminPost('/notifications/read-all');
}

export function getAnnouncementPopup(): Promise<AnnouncementPopupList> {
  return adminGet<AnnouncementPopupList>('/me/announcements/popup');
}

export { markAnnouncementRead } from './announcements';

/**
 * Inbox items are a merged view: kind=notification reads via
 * /notifications/{id}/read, kind=announcement via /announcements/{id}/read.
 */
export function markInboxItemRead(item: NotificationItem): Promise<unknown> {
  if (item.kind === 'announcement') {
    return markAnnouncementRead(item.announcement_id ?? item.id);
  }
  return markNotificationRead(item.id);
}
