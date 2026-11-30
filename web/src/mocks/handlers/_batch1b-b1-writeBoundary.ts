import { http, type HttpHandler } from 'msw';

import { failV1, v1Base } from './_v1';

const WRITE_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
const adminPrefix = v1Base.replace(/\/+$/, '');

/** b1 两页允许成功的普通写入；最终收口时只需要把这些规则并入总写边界。 */
export const B1_ALLOWED_WRITES: Array<{ method: string; pattern: RegExp }> = [
  { method: 'POST', pattern: /^\/files$/ },
  { method: 'DELETE', pattern: /^\/files\/[^/]+$/ },
  { method: 'POST', pattern: /^\/files\/cleanup$/ },
  { method: 'POST', pattern: /^\/notifications\/[^/]+\/read$/ },
  { method: 'POST', pattern: /^\/notifications\/read-all$/ },
  { method: 'POST', pattern: /^\/announcements\/[^/]+\/read$/ },
];

const B1_WRITE_RESOURCES: RegExp[] = [
  /^\/files(?:\/|$)/,
  /^\/notifications(?:\/|$)/,
  /^\/announcements\/[^/]+\/read$/,
];

function adminPath(url: URL): string | null {
  if (!url.pathname.startsWith(adminPrefix)) return null;
  return url.pathname.slice(adminPrefix.length) || '/';
}

function allowed(method: string, path: string): boolean {
  return B1_ALLOWED_WRITES.some((rule) => rule.method === method && rule.pattern.test(path));
}

/**
 * b1 自己的写边界片段：只裁决文件与站内通知相关写入，不替其他组放行或拦截。
 * 当前总入口仍由 1a 边界先拦截；本文件供四路收口时合并核对。
 */
export default [
  http.all(`${adminPrefix}/*`, ({ request }) => {
    const method = request.method.toUpperCase();
    if (!WRITE_METHODS.has(method)) return undefined;
    const path = adminPath(new URL(request.url));
    if (path === null || !B1_WRITE_RESOURCES.some((pattern) => pattern.test(path))) return undefined;
    if (allowed(method, path)) return undefined;
    return failV1(403, 'BATCH_WRITE_UNAVAILABLE', '当前版本暂未开放这个操作，请等高危核验接口就绪后再试');
  }),
] satisfies HttpHandler[];
