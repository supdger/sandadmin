import type { Page } from '@playwright/test';

import { isRealAcceptance } from './env';

/** 给 dev+MSW 环境补首次安装 `/api/setup/*`；真实验收环境直接打真实后端。 */
export async function installSetupMock(page: Page, options: { token: string; reloadSignaled?: boolean }): Promise<void> {
  if (isRealAcceptance) {
    return;
  }
  await page.evaluate(async (rawOptions) => {
    // @ts-expect-error Vite 只在浏览器运行时解析这个绝对开发路径
    const browserModule = await import('/src/mocks/browser.ts');
    // @ts-expect-error Vite 只在浏览器运行时解析这个依赖预构建路径
    const msw = await import('/node_modules/.vite/deps/msw.js');
    type ResolverContext = { request: Request };
    type Resolver = (context: ResolverContext) => unknown;
    type HttpMethod = (path: string, resolver: Resolver) => unknown;
    const http = msw.http as unknown as Record<'get' | 'post', HttpMethod>;
    const response = msw.HttpResponse as unknown as {
      json: (body: unknown, init?: { status?: number; headers?: Record<string, string> }) => unknown;
    };
    let installed = false;
    const ok = (data: unknown, status = 200) =>
      response.json({ code: 'OK', message: '操作成功', data, request_id: `setup-${Math.random().toString(36).slice(2, 10)}` }, { status });
    const fail = (status: number, code: string, message: string) =>
      response.json({ code, message, request_id: `setup-${Math.random().toString(36).slice(2, 10)}` }, { status });
    const tokenOk = (request: Request) => request.headers.get('x-setup-token') === rawOptions.token;
    const requireToken = (request: Request) =>
      tokenOk(request) ? null : fail(403, 'SETUP_TOKEN_INVALID', '一次性安装令牌不正确，请从启动终端或 server/runtime/setup.token 复制');

    browserModule.worker.use(
      http.get('/api/setup/status', ({ request }) => {
        if (installed) {
          return ok({ installed: true, lock_exists: true, admin_exists: true });
        }
        const tokenFailure = requireToken(request);
        if (tokenFailure && request.headers.get('x-setup-token')) {
          return tokenFailure;
        }
        return ok({ installed: false, lock_exists: false, admin_exists: false });
      }),
      http.get('/api/setup/env-check', ({ request }) => {
        const tokenFailure = requireToken(request);
        if (tokenFailure && request.headers.get('x-setup-token')) {
          return tokenFailure;
        }
        return ok({
          passed: true,
          items: [
            { key: 'runtime', name: '运行环境', ok: true, detail: '正常' },
            { key: 'database', name: '数据库', ok: true, detail: '验收数据库可用' },
            { key: 'writable', name: '目录权限', ok: true, detail: '数据目录可写' },
          ],
        });
      }),
      http.post('/api/setup/test-db', ({ request }) => {
        const tokenFailure = requireToken(request);
        if (tokenFailure) return tokenFailure;
        return ok({ ok: true, driver: 'PostgreSQL', server_version: '15.8', message: '连接成功' });
      }),
      http.post('/api/setup/install', ({ request }) => {
        const tokenFailure = requireToken(request);
        if (tokenFailure) return tokenFailure;
        installed = true;
        return ok({
          installed: true,
          admin_user_id: 1,
          reload_signaled: rawOptions.reloadSignaled !== false,
          message: '安装完成',
        });
      }),
    );
  }, options);
}
