import { http, type HttpHandler } from 'msw';

import { failV1, v1Base } from './_v1';

const WRITE_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
const READONLY_RESOURCES = ['/login-logs', '/online-users', '/audit-logs'];

function isReadonlyResource(path: string): boolean {
  return READONLY_RESOURCES.some((resource) => path === resource || path.startsWith(`${resource}/`));
}

/**
 * 登录日志与操作审计只读；在线人员的会话吊销属高危写，
 * 等真实会话与再验证接口到位后才能接成功响应。
 */
export default [
  http.all(`${v1Base}/*`, ({ request }) => {
    const method = request.method.toUpperCase();
    if (!WRITE_METHODS.has(method)) return undefined;
    const path = new URL(request.url).pathname.slice(v1Base.length) || '/';
    if (!isReadonlyResource(path)) return undefined;
    return failV1(403, 'BATCH_WRITE_UNAVAILABLE', '当前版本暂未开放这个操作，请等高危核验接口就绪后再试');
  }),
] satisfies HttpHandler[];
