import { http, type HttpHandler } from 'msw';

import type { AuditLog } from '@/api/v1/auditLogs';
import type { Page } from '@/api/v1/types';
import { failV1, okV1, queryPage, queryParam, requirePermission, v1Base } from './_v1';
import { mockAuditLogs } from './_securityLogSeed';

const AUDIT_LOGS_PERMISSION = 'system:audit-log:index';

// 与 server/src/Infra/Audit/AuditModuleOptions.php 的宿主模块口径保持一致。
const HOST_MODULE_OPTIONS = [
  ['user', '用户管理'],
  ['dept', '部门管理'],
  ['post', '岗位管理'],
  ['role', '角色权限'],
  ['menu', '菜单管理'],
  ['dict', '数据字典'],
  ['file', '附件管理'],
  ['announcement', '系统公告'],
  ['setting', '系统设置'],
  ['schedule', '定时任务'],
  ['login_log', '登录日志'],
  ['audit_log', '操作日志'],
  ['plugin', '插件管理'],
  ['update', '系统更新'],
  ['setup', '首次设置'],
  ['auth', '认证会话'],
  ['me', '个人中心'],
  ['dashboard', '工作台'],
  ['client', '接入应用'],
  ['sand_ai', 'AI 服务商'],
] as const;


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
  http.get(`${v1Base}/audit-logs/module-options`, ({ request }) => {
    const auth = requirePermission(request, AUDIT_LOGS_PERMISSION);
    if ('response' in auth) return auth.response;
    return okV1({ items: HOST_MODULE_OPTIONS.map(([key, name]) => ({ key, name })) });
  }),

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
