import { http, type HttpHandler } from 'msw';

import { env } from '@/config/env';
import { fail } from './_shared';
import { failV1, v1Base } from './_v1';

const WRITE_METHODS = new Set(['POST', 'PUT', 'PATCH', 'DELETE']);
export const WRITE_BOUNDARY_TEST_KEY = 'sandadmin.test.batch1a_write_boundary';
const apiPrefix = env.apiBaseUrl.replace(/\/+$/, '');
const adminPrefix = v1Base.replace(/\/+$/, '');

function pathAfterPrefix(url: URL, prefix: string): string | null {
  if (!url.pathname.startsWith(prefix)) return null;
  return url.pathname.slice(prefix.length) || '/';
}

function matches(path: string, pattern: RegExp): boolean {
  return pattern.test(path);
}

/** 第一批允许成功的普通写入；其余写操作一律不能 mock 成成功。 */
const ALLOWED_ADMIN_WRITES: Array<{ method: string; pattern: RegExp }> = [
  { method: 'POST', pattern: /^\/depts$/ },
  { method: 'PUT', pattern: /^\/depts\/[^/]+$/ },
  { method: 'DELETE', pattern: /^\/depts\/[^/]+$/ },
  { method: 'POST', pattern: /^\/posts$/ },
  { method: 'PUT', pattern: /^\/posts\/[^/]+$/ },
  { method: 'DELETE', pattern: /^\/posts\/[^/]+$/ },
  { method: 'POST', pattern: /^\/dicts$/ },
  { method: 'PUT', pattern: /^\/dicts\/[^/]+$/ },
  { method: 'DELETE', pattern: /^\/dicts\/[^/]+$/ },
  { method: 'POST', pattern: /^\/dicts\/[^/]+\/items$/ },
  { method: 'PUT', pattern: /^\/dicts\/items\/sort$/ },
  { method: 'PUT', pattern: /^\/dicts\/items\/[^/]+(?:\/status)?$/ },
  { method: 'DELETE', pattern: /^\/dicts\/items\/[^/]+$/ },
  { method: 'POST', pattern: /^\/users$/ },
  { method: 'PUT', pattern: /^\/users\/[^/]+$/ },
  { method: 'PUT', pattern: /^\/params$/ },
  { method: 'POST', pattern: /^\/recycle-bin\/items\/[^/]+\/restore$/ },
  { method: 'DELETE', pattern: /^\/recycle-bin\/items\/[^/]+$/ },
  // 访问上报是只读页面的被动记录，不是用户提交的业务改动。
  { method: 'POST', pattern: /^\/dashboard\/visits$/ },
];

// 日常登录与点选验证码属「等登录链到位后再排」的提交，本批不放行；
// 进后台只走一键进入（dev-login）和退出。
const ALLOWED_LEGACY_WRITES = new Set([
  'POST /auth/dev-login',
  'POST /auth/logout',
]);

function isAllowedAdminWrite(method: string, path: string): boolean {
  return ALLOWED_ADMIN_WRITES.some((rule) => rule.method === method && matches(path, rule.pattern));
}

function isWriteBoundaryActive(): boolean {
  if (import.meta.env.MODE !== 'test') return true;
  return globalThis.localStorage?.getItem(WRITE_BOUNDARY_TEST_KEY) === '1';
}

/**
 * 第一批 mock 写入边界。真实后端未完成高危核验前，非本批普通 CRUD
 * 在浏览器演示里也必须失败；单测默认保留领域 mock 的完整写流程，
 * 只有边界集成测试用专用本地键显式打开。
 */
export default [
  http.all(`${apiPrefix}/*`, ({ request }) => {
    if (!isWriteBoundaryActive()) return undefined;
    const method = request.method.toUpperCase();
    if (!WRITE_METHODS.has(method)) return undefined;
    const url = new URL(request.url);

    const adminPath = pathAfterPrefix(url, adminPrefix);
    if (adminPath !== null) {
      if (isAllowedAdminWrite(method, adminPath)) return undefined;
      return failV1(403, 'BATCH_WRITE_UNAVAILABLE', '当前版本暂未开放这个操作，请等高危核验接口就绪后再试');
    }

    const legacyPath = pathAfterPrefix(url, apiPrefix);
    if (legacyPath !== null && ALLOWED_LEGACY_WRITES.has(`${method} ${legacyPath}`)) {
      return undefined;
    }
    return fail(4030, '当前版本暂未开放这个操作，请等高危核验接口就绪后再试');
  }),
] satisfies HttpHandler[];

// 该文件本身就是边界 handler，不返回空数组。
