import { http, type HttpHandler } from 'msw';

import { announcementReadTime, inboxAnnouncements } from './data';
import { isRecord, readStorageJson, writeStorageJson } from './_mockStorage';
import { okV1, queryPage, requireUser, v1Base } from './_v1';

const base = v1Base;
const READ_STORAGE_KEY = 'sandadmin.mock.batch1b.notifications.read';
// 演示种子时间横跨过去和未来；静态 mock 的「全部已读」要覆盖全部种子。
const READ_ALL_SENTINEL = '9999-12-31T23:59:59.000Z';

interface NotificationSeed {
  kind: 'notification' | 'announcement';
  source_code: string | null;
  text: string;
  title: string | null;
  announcement_id: string | null;
  link: string | null;
  create_time: string;
}

interface InboxItem extends NotificationSeed {
  id: string;
  read_time: string | null;
  pinned?: boolean;
}

interface ReadState {
  read_all_time: string | null;
  items: Record<string, string>;
}

function iso(daysAgo: number, hour = 10, minute = 0): string {
  const date = new Date();
  date.setDate(date.getDate() - daysAgo);
  date.setHours(hour, minute, 0, 0);
  return date.toISOString();
}

const NOTIFICATION_SEEDS: NotificationSeed[] = [
  { kind: 'notification', source_code: 'system', text: '你的密码已在另一台设备上修改，其余登录已退出', title: null, announcement_id: null, link: '/profile?tab=security', create_time: iso(0, 8, 0) },
  { kind: 'notification', source_code: 'system', text: '系统将于本周日凌晨 2:00 至 4:00 进行维护', title: null, announcement_id: null, link: null, create_time: iso(0, 9, 30) },
  { kind: 'notification', source_code: 'sand-ai', text: '智能助手插件已升级，使用起来会更顺畅', title: null, announcement_id: null, link: null, create_time: iso(1, 14, 10) },
  { kind: 'notification', source_code: 'workflow', text: '你有 1 条流程审批等你处理', title: null, announcement_id: null, link: '/todos', create_time: iso(1, 16, 45) },
  { kind: 'notification', source_code: 'system', text: '新用户「李四」已完成注册', title: null, announcement_id: null, link: null, create_time: iso(2, 10, 5) },
  { kind: 'notification', source_code: 'system', text: '「运营部」本月考勤已汇总完成', title: null, announcement_id: null, link: null, create_time: iso(2, 15, 20) },
  { kind: 'notification', source_code: 'system', text: '你的登录密码将在 7 天后到期，请及时修改', title: null, announcement_id: null, link: '/profile?tab=security', create_time: iso(3, 9, 0) },
  { kind: 'notification', source_code: 'system', text: '管理员重置了你的登录密码', title: null, announcement_id: null, link: '/profile?tab=security', create_time: iso(4, 11, 30) },
  { kind: 'notification', source_code: 'system', text: '「选项管理」模块数据已完成本周备份', title: null, announcement_id: null, link: null, create_time: iso(5, 8, 15) },
  { kind: 'notification', source_code: 'system', text: '新版本已发布，打开页面会更快', title: null, announcement_id: null, link: null, create_time: iso(6, 17, 40) },
  { kind: 'notification', source_code: 'system', text: '「王五」提交了请假申请，等待审批', title: null, announcement_id: null, link: '/todos', create_time: iso(7, 13, 25) },
  { kind: 'notification', source_code: 'system', text: '系统检测到一次异常登录尝试，已记录日志', title: null, announcement_id: null, link: null, create_time: iso(8, 23, 50) },
  { kind: 'notification', source_code: 'system', text: '「客服部」团建报名截止时间为下周五', title: null, announcement_id: null, link: null, create_time: iso(9, 10, 0) },
  { kind: 'notification', source_code: 'system', text: '季度安全培训材料已更新，请查收', title: null, announcement_id: null, link: null, create_time: iso(10, 14, 35) },
  { kind: 'notification', source_code: 'system', text: '「新员工培训」课程表已发布', title: null, announcement_id: null, link: null, create_time: iso(12, 9, 20) },
  { kind: 'notification', source_code: 'system', text: '上个月的系统使用报告已生成', title: null, announcement_id: null, link: null, create_time: iso(15, 16, 10) },
  { kind: 'notification', source_code: 'system', text: '「赵六」的账号已停用', title: null, announcement_id: null, link: null, create_time: iso(18, 11, 45) },
  { kind: 'notification', source_code: 'system', text: '存储空间使用率达到 70%，请关注', title: null, announcement_id: null, link: null, create_time: iso(20, 8, 30) },
  { kind: 'notification', source_code: 'system', text: '年度信息安全考试即将开始', title: null, announcement_id: null, link: null, create_time: iso(25, 15, 55) },
  { kind: 'notification', source_code: 'system', text: '「周报模板」已更新到最新版本', title: null, announcement_id: null, link: null, create_time: iso(30, 10, 25) },
];

function emptyReadState(): ReadState {
  return { read_all_time: null, items: {} };
}

function readReadState(): ReadState {
  const stored = readStorageJson(READ_STORAGE_KEY);
  if (!isRecord(stored)) return emptyReadState();
  const items = isRecord(stored.items)
    ? Object.fromEntries(
        Object.entries(stored.items).filter((entry): entry is [string, string] => typeof entry[1] === 'string'),
      )
    : {};
  return {
    read_all_time: typeof stored.read_all_time === 'string' ? stored.read_all_time : null,
    items,
  };
}

function writeReadState(state: ReadState): void {
  writeStorageJson(READ_STORAGE_KEY, state);
}

function seedItems(): InboxItem[] {
  return NOTIFICATION_SEEDS.map((seed, index) => ({
    ...seed,
    id: `ntf-${String(index + 1).padStart(3, '0')}`,
    read_time: null,
  }));
}

function inboxItems(user: Parameters<typeof inboxAnnouncements>[0]): InboxItem[] {
  const items = seedItems();
  for (const announcement of inboxAnnouncements(user)) {
    items.push({
      id: announcement.id,
      kind: 'announcement',
      source_code: null,
      text: announcement.title,
      title: announcement.title,
      announcement_id: announcement.id,
      link: null,
      create_time: announcement.published_time,
      read_time: null,
      pinned: announcement.pinned,
    });
  }
  items.sort((a, b) => {
    if (Boolean(a.pinned) !== Boolean(b.pinned)) return a.pinned ? -1 : 1;
    return b.create_time.localeCompare(a.create_time);
  });
  return items;
}

function readTimeOf(item: InboxItem, username: string): string | null {
  const state = readReadState();
  const key = `${item.kind}:${item.id}`;
  const local = state.items[key] ?? null;
  if (local) return local;
  if (state.read_all_time && item.create_time <= state.read_all_time) {
    return state.read_all_time;
  }
  return item.kind === 'announcement' ? announcementReadTime(item.id, username) : null;
}

function rememberRead(kind: 'notification' | 'announcement', id: string): void {
  const state = readReadState();
  state.items[`${kind}:${id}`] = new Date().toISOString();
  writeReadState(state);
}

export default [
  http.get(`${base}/notifications`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    const unreadOnly = url.searchParams.get('unread_only') === 'true';
    const { page, page_size: pageSize } = queryPage(url);
    const items = inboxItems(auth.user)
      .map((item) => ({ ...item, read_time: readTimeOf(item, auth.user.username) }))
      .filter((item) => !unreadOnly || item.read_time === null);
    const start = (page - 1) * pageSize;
    return okV1({
      items: items.slice(start, start + pageSize),
      total: items.length,
      page,
      page_size: pageSize,
    });
  }),

  http.get(`${base}/notifications/unread-count`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const count = inboxItems(auth.user).filter((item) => readTimeOf(item, auth.user.username) === null).length;
    return okV1({ count });
  }),

  http.post(`${base}/notifications/:notificationId/read`, ({ request, params }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    rememberRead('notification', String(params.notificationId));
    return okV1({ read: true });
  }),

  http.post(`${base}/notifications/read-all`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const state = readReadState();
    state.read_all_time = READ_ALL_SENTINEL;
    writeReadState(state);
    return okV1({ read: true });
  }),

  http.post(`${base}/announcements/:announcementId/read`, ({ request, params }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    rememberRead('announcement', String(params.announcementId));
    return okV1({ read: true });
  }),
] satisfies HttpHandler[];
