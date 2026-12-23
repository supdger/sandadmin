import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { AuditLogItem, LoginLogItem } from '@/api/v1/logs';
import { failV1, okV1, queryPage, queryParam, requirePermission, v1Base } from './_v1';

const LOGIN_PERMISSION = 'system:login-log:index';
const AUDIT_PERMISSION = 'system:audit-log:index';

const loginLogs: LoginLogItem[] = [
  {
    id: '9002',
    user_id: 'u-admin',
    username_input: 'admin',
    succeeded: true,
    reason: null,
    ip: '203.0.*.*',
    location: '山东青岛',
    device_label: 'Chrome / Windows',
    user_agent: 'Mozilla/5.0 Chrome/126',
    login_time: '2026-06-10T10:30:00+08:00',
  },
  {
    id: '9001',
    user_id: null,
    username_input: '138****0003',
    succeeded: false,
    reason: 'bad_password',
    ip: '198.51.*.*',
    location: '上海',
    device_label: 'Safari / iPhone',
    user_agent: 'Mozilla/5.0 iPhone Safari/604.1',
    login_time: '2026-06-09T21:12:00+08:00',
  },
  {
    id: '9000',
    user_id: null,
    username_input: 'v***@example.com',
    succeeded: false,
    reason: 'captcha_failed',
    ip: '192.0.*.*',
    location: '北京',
    device_label: 'Edge / Windows',
    user_agent: 'Mozilla/5.0 Edge/126',
    login_time: '2026-06-01T08:00:00+08:00',
  },
];

const auditLogs: AuditLogItem[] = [
  {
    id: '8002',
    actor_type: 'user',
    actor_id: 'u-admin',
    actor_name: '系统管理员',
    module: 'role',
    action: 'update',
    action_text: '保存了角色运营专员的权限',
    target_type: 'role',
    target_id: 'role-ops',
    target_label: '运营专员',
    succeeded: true,
    changes: {
      permission_codes: { before: ['system:user:index'], after: ['system:user:index', 'system:dict:index'] },
    },
    ip: '203.0.*.*',
    location: '山东青岛',
    device_label: 'Chrome / Windows',
    request_id: 'req-audit-8002',
    create_time: '2026-06-10T10:40:00+08:00',
  },
  {
    id: '8001',
    actor_type: 'user',
    actor_id: 'u-admin',
    actor_name: '系统管理员',
    module: 'user',
    action: 'update',
    action_text: '编辑了用户张三',
    target_type: 'user',
    target_id: 'u-zhangsan',
    target_label: '张三',
    succeeded: true,
    changes: {
      phone: { before: '[已脱敏]', after: '[已脱敏]' },
      nickname: { before: '[已脱敏]', after: '[已脱敏]' },
    },
    ip: '203.0.*.*',
    location: '山东青岛',
    device_label: 'Chrome / Windows',
    request_id: 'req-audit-8001',
    create_time: '2026-06-09T16:20:00+08:00',
  },
  {
    id: '8000',
    actor_type: 'user',
    actor_id: 'u-admin',
    actor_name: '系统管理员',
    module: 'menu',
    action: 'update',
    action_text: '调整了菜单排序',
    target_type: 'menu',
    target_id: 'system',
    target_label: '系统',
    succeeded: false,
    changes: null,
    ip: null,
    location: '',
    device_label: '',
    request_id: 'req-audit-8000',
    create_time: '2026-06-01T09:00:00+08:00',
  },
];

function filterTime(value: string, endOfDay: boolean): number {
  if (/^\d{4}-\d{2}-\d{2}$/.test(value)) {
    return new Date(`${value}T${endOfDay ? '23:59:59.999' : '00:00:00'}Z`).getTime();
  }
  return new Date(value).getTime();
}

function dateMatches(time: string, start: string, end: string): boolean {
  const at = new Date(time).getTime();
  if (start && at < filterTime(start, false)) return false;
  if (end && at > filterTime(end, true)) return false;
  return true;
}

function pageOf<T>(items: T[], url: URL) {
  const { page, page_size } = queryPage(url);
  return {
    items: items.slice((page - 1) * page_size, page * page_size),
    total: items.length,
    page,
    page_size,
  };
}

export default [
  http.get(`${v1Base}/login-logs`, ({ request }) => {
    const auth = requirePermission(request, LOGIN_PERMISSION);
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    if (queryParam(url, 'keyword') === '__error__') {
      return failV1(500, 'INTERNAL_ERROR', '系统出了点问题，请稍后再试');
    }
    const keyword = queryParam(url, 'keyword');
    const result = queryParam(url, 'result');
    const start = queryParam(url, 'start_time');
    const end = queryParam(url, 'end_time');
    const filtered = loginLogs.filter((item) => {
      if (keyword && item.username_input.toLowerCase() !== keyword.toLowerCase()) return false;
      if (result && (result === 'success') !== item.succeeded) return false;
      return dateMatches(item.login_time ?? '', start, end);
    });
    return okV1(pageOf(filtered, url));
  }),

  http.get(`${v1Base}/audit-logs/module-options`, ({ request }) => {
    const auth = requirePermission(request, AUDIT_PERMISSION);
    if ('response' in auth) return auth.response;
    return okV1({
      items: [
        { key: 'user', name: '用户管理' },
        { key: 'role', name: '角色权限' },
        { key: 'menu', name: '菜单管理' },
        { key: 'dict', name: '数据字典' },
      ],
    });
  }),

  http.get(`${v1Base}/audit-logs`, ({ request }) => {
    const auth = requirePermission(request, AUDIT_PERMISSION);
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    if (queryParam(url, 'keyword') === '__error__') {
      return failV1(500, 'INTERNAL_ERROR', '系统出了点问题，请稍后再试');
    }
    const keyword = queryParam(url, 'keyword');
    const result = queryParam(url, 'result');
    const module = queryParam(url, 'module');
    const start = queryParam(url, 'start_time');
    const end = queryParam(url, 'end_time');
    const filtered = auditLogs.filter((item) => {
      const haystack = `${item.actor_name}${item.action_text}${item.target_label}${item.target_id}${item.request_id}`;
      if (keyword && !haystack.includes(keyword)) return false;
      if (module && item.module !== module) return false;
      if (result && (result === 'success') !== item.succeeded) return false;
      return dateMatches(item.create_time ?? '', start, end);
    });
    return okV1(pageOf(filtered, url));
  }),
] satisfies HttpHandler[];
