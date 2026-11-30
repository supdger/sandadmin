import { http, type HttpHandler } from 'msw';

import type { LoginLog, LoginLogPage } from '@/api/v1/loginLogs';
import { failV1, okV1, queryPage, queryParam, requireUser, v1Base } from './_v1';
import { mockLoginLogs, type MockLoginLog } from './_securityLogData';

const ALL_LOGS_PERMISSION = 'system:login-log:index';

function toLoginLog(item: MockLoginLog): LoginLog {
  return {
    id: item.id,
    username_input: item.username_input,
    nickname: item.nickname,
    succeeded: item.succeeded,
    reason: item.reason,
    ip: item.ip,
    location: item.location,
    device_label: item.device_label,
    login_time: item.login_time,
  };
}

function inTimeRange(time: string, from: string, to: string): boolean {
  const value = new Date(time).getTime();
  if (from && value < new Date(`${from}T00:00:00`).getTime()) return false;
  if (to && value > new Date(`${to}T23:59:59.999`).getTime()) return false;
  return true;
}

function toPage(items: LoginLog[], page: number, pageSize: number, scope: 'all' | 'self'): LoginLogPage {
  const start = (page - 1) * pageSize;
  return {
    items: items.slice(start, start + pageSize),
    total: items.length,
    page,
    page_size: pageSize,
    scope,
  };
}

export default [
  http.get(`${v1Base}/login-logs`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    if (queryParam(url, 'mock_fault') === '1') {
      return failV1(500, 'INTERNAL_ERROR', '登录日志查询失败，请稍后再试');
    }

    const canViewAll =
      auth.user.permissions.includes('*') || auth.user.permissions.includes(ALL_LOGS_PERMISSION);
    const from = queryParam(url, 'login_time_from');
    const to = queryParam(url, 'login_time_to');
    const result = queryParam(url, 'result');
    const { page, page_size: pageSize } = queryPage(url);

    const items = mockLoginLogs
      .filter((item) => canViewAll || item.owner_username === auth.user.username)
      .filter((item) => inTimeRange(item.login_time, from, to))
      .filter((item) => {
        if (result === 'succeeded') return item.succeeded;
        if (result === 'failed') return !item.succeeded;
        return true;
      })
      .map(toLoginLog);
    return okV1(toPage(items, page, pageSize, canViewAll ? 'all' : 'self'));
  }),
] satisfies HttpHandler[];
