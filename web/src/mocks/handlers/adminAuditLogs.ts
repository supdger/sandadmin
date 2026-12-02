import { http, type HttpHandler } from 'msw';

import type { AuditLog } from '@/api/v1/auditLogs';
import type { Page } from '@/api/v1/types';
import { failV1, okV1, queryPage, queryParam, requirePermission, v1Base } from './_v1';
import { mockAuditLogs } from './_securityLogData';

const AUDIT_LOGS_PERMISSION = 'system:audit-log:index';

function inTimeRange(time: string, from: string, to: string): boolean {
  const value = new Date(time).getTime();
  if (from && value < new Date(`${from}T00:00:00`).getTime()) return false;
  if (to && value > new Date(`${to}T23:59:59.999`).getTime()) return false;
  return true;
}

function toPage(items: AuditLog[], page: number, pageSize: number): Page<AuditLog> {
  const start = (page - 1) * pageSize;
  return {
    items: items.slice(start, start + pageSize),
    total: items.length,
    page,
    page_size: pageSize,
  };
}

export default [
  http.get(`${v1Base}/audit-logs`, ({ request }) => {
    const auth = requirePermission(request, AUDIT_LOGS_PERMISSION);
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    if (queryParam(url, 'mock_fault') === '1') {
      return failV1(500, 'INTERNAL_ERROR', '操作审计查询失败，请稍后再试');
    }

    const from = queryParam(url, 'create_time_from');
    const to = queryParam(url, 'create_time_to');
    const actor = queryParam(url, 'actor');
    const module = queryParam(url, 'module');
    const { page, page_size: pageSize } = queryPage(url);

    const items = mockAuditLogs
      .filter((item) => inTimeRange(item.create_time, from, to))
      .filter((item) => (actor ? item.actor_name.includes(actor) : true))
      .filter((item) => (module ? item.module === module : true));
    return okV1(toPage(items, page, pageSize));
  }),
] satisfies HttpHandler[];
