import type { HttpHandler } from 'msw';
import { http, HttpResponse } from 'msw';

import type { ApiKeyItem, ImportPrecheck, OpsSchedule, OpsTaskLog, OpsTaskRun, PluginDependencyRow, PluginEcosystemItem, TransferTask, WebhookDelivery } from '@/api/v1/ops';
import { failV1, okV1, queryPage, queryParam, requirePermission, v1Base } from './_v1';

const transfers: TransferTask[] = [
  {
    id: 'transfer-1',
    kind: 'all',
    state: 'succeeded',
    file_name: 'config-dictionary-20261208.json',
    create_time: '2026-12-08T10:00:00Z',
    finish_time: '2026-12-08T10:01:00Z',
    error_message: null,
  },
];

const taskRuns: OpsTaskRun[] = [
  {
    id: 'task-dead-1',
    type: 'config.import',
    state: 'failed',
    progress: 64,
    stage: '写入配置',
    attempt: 3,
    max_attempts: 3,
    available_time: '2026-12-08T10:05:00Z',
    dead_letter_time: '2026-12-08T10:08:00Z',
    error_message: '第 18 行配置值格式不正确',
    create_time: '2026-12-08T10:00:00Z',
    start_time: '2026-12-08T10:01:00Z',
    finish_time: '2026-12-08T10:08:00Z',
  },
  {
    id: 'task-run-1',
    type: 'user.export',
    state: 'succeeded',
    progress: 100,
    stage: null,
    attempt: 1,
    max_attempts: 3,
    available_time: null,
    dead_letter_time: null,
    error_message: null,
    create_time: '2026-12-08T09:00:00Z',
    start_time: '2026-12-08T09:01:00Z',
    finish_time: '2026-12-08T09:03:00Z',
  },
];

const schedules: OpsSchedule[] = [
  {
    code: 'host.log-cleanup',
    name: '日志清理',
    state: 'enabled',
    schedule_text: '每天 02:30',
    next_run_time: '2026-12-09T02:30:00Z',
    last_run_time: '2026-12-08T02:30:00Z',
    last_state: 'succeeded',
  },
];

const logs: OpsTaskLog[] = [
  { id: 'log-1', task_id: 'task-dead-1', level: 'info', message: '开始导入配置', create_time: '2026-12-08T10:01:00Z' },
  { id: 'log-2', task_id: 'task-dead-1', level: 'error', message: '第 18 行配置值格式不正确', create_time: '2026-12-08T10:08:00Z' },
];

const apiKeys: ApiKeyItem[] = [
  {
    id: 'key-1',
    key_id: 'ak_demo',
    name: '报表系统',
    scopes: ['task:read', 'webhook:write'],
    state: 'active',
    create_time: '2026-12-01T08:00:00Z',
    expire_time: null,
    last_used_time: '2026-12-08T09:30:00Z',
  },
];

const deliveries: WebhookDelivery[] = [
  {
    id: 'delivery-1',
    subscription_id: 'sub-1',
    topic: 'task.finished',
    target_url: 'https://example.com/webhook',
    state: 'succeeded',
    response_status: 200,
    attempt: 1,
    error_message: null,
    create_time: '2026-12-08T09:00:00Z',
    finish_time: '2026-12-08T09:00:03Z',
  },
];

const ecosystem: PluginEcosystemItem[] = [
  {
    code: 'sand-hello',
    name: '示例插件',
    version: '1.0.0',
    state: 'enabled',
    dependencies: {},
    dependents: [],
    lifecycle_message: null,
    update_time: '2026-12-08T08:00:00Z',
  },
  {
    code: 'sand-report',
    name: '报表中心',
    version: '2.1.0',
    state: 'disabled',
    dependencies: { 'sand-hello': '^1.0.0' },
    dependents: [],
    lifecycle_message: '由管理员停用',
    update_time: '2026-12-08T08:10:00Z',
  },
];

const matrix: PluginDependencyRow[] = [
  { code: 'sand-hello', requires_host: '^1.0.0', requires_php: '>=8.4', dependencies: {}, compatible: true, problems: [] },
  { code: 'sand-report', requires_host: '^1.0.0', requires_php: '>=8.4', dependencies: { 'sand-hello': '^1.0.0' }, compatible: true, problems: [] },
];

function paged<T>(items: T[], url: URL) {
  const { page, page_size } = queryPage(url);
  const start = (page - 1) * page_size;
  return { items: items.slice(start, start + page_size), total: items.length, page, page_size };
}

export default [
  http.get(`${v1Base}/ops/config-transfers/exports`, ({ request }) => {
    const auth = requirePermission(request, 'ops:config-transfer:index');
    if ('response' in auth) return auth.response;
    return okV1(paged(transfers, new URL(request.url)));
  }),
  http.post(`${v1Base}/ops/config-transfers/exports`, async ({ request }) => {
    const auth = requirePermission(request, 'ops:config-transfer:export');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as { kind?: TransferTask['kind'] };
    const item: TransferTask = {
      id: `transfer-${transfers.length + 1}`,
      kind: body.kind ?? 'all',
      state: 'succeeded',
      file_name: 'sandadmin-transfer.json',
      create_time: new Date().toISOString(),
      finish_time: new Date().toISOString(),
      error_message: null,
    };
    transfers.unshift(item);
    return okV1(item, { status: 201 });
  }),
  http.get(`${v1Base}/ops/config-transfers/exports/:taskId/download`, ({ request }) => {
    const auth = requirePermission(request, 'ops:config-transfer:export');
    if ('response' in auth) return auth.response;
    return new HttpResponse('{"config":{},"dictionary":{}}', {
      headers: { 'content-type': 'application/json', 'content-disposition': 'attachment; filename="sandadmin-transfer.json"' },
    });
  }),
  http.post(`${v1Base}/ops/config-transfers/imports/precheck`, ({ request }) => {
    const auth = requirePermission(request, 'ops:config-transfer:import');
    if ('response' in auth) return auth.response;
    const result: ImportPrecheck = {
      batch_id: 'batch-1',
      file_name: 'import.json',
      row_count: 2,
      change_count: 2,
      issue_count: 0,
      expires_time: '2026-12-08T12:00:00Z',
      items: [
        { id: 'diff-1', target_type: 'config', target_key: 'site.title', change_type: 'update', before: '旧后台', after: '新后台', issues: [] },
        { id: 'diff-2', target_type: 'dictionary', target_key: 'task_state', change_type: 'create', before: null, after: { label: '死信' }, issues: [] },
      ],
    };
    return okV1(result);
  }),
  http.post(`${v1Base}/ops/config-transfers/imports/:batchId/confirm`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:config-transfer:import');
    if ('response' in auth) return auth.response;
    if (params.batchId !== 'batch-1') return failV1(404, 'TRANSFER_BATCH_NOT_FOUND', '预检批次不存在或已过期');
    return okV1(transfers[0]);
  }),

  http.get(`${v1Base}/ops/task-runs`, ({ request }) => {
    const auth = requirePermission(request, 'ops:task:index');
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    const state = queryParam(url, 'state');
    const type = queryParam(url, 'type');
    const filtered = taskRuns.filter((item) => {
      if (type && item.type !== type) return false;
      if (state === 'dead') return Boolean(item.dead_letter_time);
      if (state) return item.state === state;
      return true;
    });
    return okV1(paged(filtered, url));
  }),
  http.get(`${v1Base}/ops/task-runs/:taskId/logs`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:task:index');
    if ('response' in auth) return auth.response;
    return okV1({ items: logs.filter((item) => item.task_id === params.taskId) });
  }),
  http.post(`${v1Base}/ops/task-runs/:taskId/retry`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:task:retry');
    if ('response' in auth) return auth.response;
    const item = taskRuns.find((entry) => entry.id === params.taskId);
    if (!item || !item.dead_letter_time) return failV1(404, 'TASK_DEAD_NOT_FOUND', '死信任务不存在');
    item.state = 'queued';
    item.dead_letter_time = null;
    item.attempt = 0;
    return okV1(item);
  }),
  http.get(`${v1Base}/ops/schedules`, ({ request }) => {
    const auth = requirePermission(request, 'ops:task:index');
    if ('response' in auth) return auth.response;
    return okV1(paged(schedules, new URL(request.url)));
  }),

  http.get(`${v1Base}/ops/open-platform/api-keys`, ({ request }) => {
    const auth = requirePermission(request, 'ops:open-platform:index');
    if ('response' in auth) return auth.response;
    return okV1(paged(apiKeys, new URL(request.url)));
  }),
  http.post(`${v1Base}/ops/open-platform/api-keys`, async ({ request }) => {
    const auth = requirePermission(request, 'ops:open-platform:issue');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as { name: string; scopes: string[] };
    const key: ApiKeyItem = {
      id: `key-${apiKeys.length + 1}`,
      key_id: `ak_${apiKeys.length + 1}`,
      name: body.name,
      scopes: body.scopes,
      state: 'active',
      create_time: new Date().toISOString(),
      expire_time: null,
      last_used_time: null,
    };
    apiKeys.unshift(key);
    return okV1({ key, secret: 'sk-demo-only-once' }, { status: 201 });
  }),
  http.post(`${v1Base}/ops/open-platform/api-keys/:keyId/rotate`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:open-platform:rotate');
    if ('response' in auth) return auth.response;
    const key = apiKeys.find((item) => item.id === params.keyId);
    if (!key) return failV1(404, 'API_KEY_NOT_FOUND', '密钥不存在');
    return okV1({ key, secret: 'sk-rotated-only-once' });
  }),
  http.post(`${v1Base}/ops/open-platform/api-keys/:keyId/revoke`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:open-platform:revoke');
    if ('response' in auth) return auth.response;
    const key = apiKeys.find((item) => item.id === params.keyId);
    if (!key) return failV1(404, 'API_KEY_NOT_FOUND', '密钥不存在');
    key.state = 'revoked';
    return okV1({});
  }),
  http.get(`${v1Base}/ops/open-platform/webhook-deliveries`, ({ request }) => {
    const auth = requirePermission(request, 'ops:open-platform:index');
    if ('response' in auth) return auth.response;
    return okV1(paged(deliveries, new URL(request.url)));
  }),

  http.get(`${v1Base}/ops/plugins/installed`, ({ request }) => {
    const auth = requirePermission(request, 'ops:plugin-ecosystem:index');
    if ('response' in auth) return auth.response;
    return okV1(paged(ecosystem, new URL(request.url)));
  }),
  http.get(`${v1Base}/ops/plugins/dependency-matrix`, ({ request }) => {
    const auth = requirePermission(request, 'ops:plugin-ecosystem:index');
    if ('response' in auth) return auth.response;
    return okV1({ items: matrix });
  }),
  http.post(`${v1Base}/ops/plugins/:code/enable`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:plugin-ecosystem:enable');
    if ('response' in auth) return auth.response;
    const item = ecosystem.find((entry) => entry.code === params.code);
    if (!item) return failV1(404, 'PLUGIN_NOT_FOUND', '插件不存在');
    item.state = 'enabled';
    return okV1(item);
  }),
  http.post(`${v1Base}/ops/plugins/:code/disable`, ({ request, params }) => {
    const auth = requirePermission(request, 'ops:plugin-ecosystem:disable');
    if ('response' in auth) return auth.response;
    const item = ecosystem.find((entry) => entry.code === params.code);
    if (!item) return failV1(404, 'PLUGIN_NOT_FOUND', '插件不存在');
    item.state = 'disabled';
    return okV1(item);
  }),
] satisfies HttpHandler[];
