import { http, type HttpHandler } from 'msw';

import type { SystemOption, SystemOptionWrite } from '@/api/v1/systemOptions';
import type { Page } from '@/api/v1/types';
import { failV1, okV1, queryPage, queryParam, requirePermission, v1Base } from './_v1';

const T0 = '2026-12-01T09:00:00';

const seedOptions: SystemOption[] = [
  {
    id: 'option-session-timeout',
    key: 'security.session_timeout_minutes',
    label: '登录保持时间',
    group: 'security',
    value_type: 'number',
    value: 120,
    choices: [],
    description: '超过多少分钟没有操作后需要重新登录',
    is_system: true,
    status: 'enabled',
    update_time: T0,
  },
  {
    id: 'option-upload-max',
    key: 'file.upload_max_mb',
    label: '上传文件上限',
    group: 'file',
    value_type: 'number',
    value: 100,
    choices: [],
    description: '单个文件允许上传的最大大小，单位 MB',
    is_system: true,
    status: 'enabled',
    update_time: T0,
  },
  {
    id: 'option-notice-mail',
    key: 'notification.email_enabled',
    label: '邮件通知',
    group: 'notification',
    value_type: 'boolean',
    value: true,
    choices: [],
    description: '关闭后系统不再发送邮件通知',
    is_system: true,
    status: 'enabled',
    update_time: T0,
  },
  {
    id: 'option-task-retry',
    key: 'task.default_retry_times',
    label: '任务失败重试次数',
    group: 'task',
    value_type: 'choice',
    value: '3',
    choices: ['1', '3', '5'],
    description: '后台任务失败后默认自动重试次数',
    is_system: false,
    status: 'disabled',
    update_time: T0,
  },
];

let options: SystemOption[] = structuredClone(seedOptions);
let optionSeq = 1;

/** 测试之间恢复配置种子，避免增删改互相污染。 */
export function resetSystemOptionsMock(): void {
  options = structuredClone(seedOptions);
  optionSeq = 1;
}

function writeValid(body: SystemOptionWrite): string | null {
  if (!body.key?.trim() || !/^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/.test(body.key)) {
    return '配置键要用小写英文、数字、下划线和点，例如 file.upload_max_mb';
  }
  if (!body.label?.trim()) return '配置名称不能为空';
  if (body.value_type === 'number' && typeof body.value !== 'number') return '数字配置要填写数字';
  if (body.value_type === 'boolean' && typeof body.value !== 'boolean') return '开关配置的值不正确';
  if ((body.value_type === 'text' || body.value_type === 'choice') && typeof body.value !== 'string') return '文本配置的值不正确';
  if (body.value_type === 'choice') {
    if (body.choices.length === 0) return '候选值至少要有一个';
    if (!body.choices.includes(String(body.value))) return '当前值必须在候选值里';
  }
  return null;
}

function valueOf(body: SystemOptionWrite): SystemOption['value'] {
  if (body.value_type === 'boolean') return body.value === true;
  if (body.value_type === 'number') return Number(body.value);
  return String(body.value);
}

function normalize(body: SystemOptionWrite): SystemOptionWrite {
  return {
    ...body,
    key: body.key.trim(),
    label: body.label.trim(),
    value: valueOf(body),
    choices: body.value_type === 'choice' ? body.choices.map((choice) => choice.trim()).filter(Boolean) : [],
    description: body.description?.trim() ? body.description.trim() : null,
  };
}

function touch(item: SystemOption): SystemOption {
  return { ...item, update_time: new Date().toISOString() };
}

export default [
  http.get(`${v1Base}/settings/options`, ({ request }) => {
    const auth = requirePermission(request, 'system:settings:index');
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    const keyword = queryParam(url, 'keyword');
    const group = queryParam(url, 'group');
    const filtered = options.filter((item) => {
      if (group && item.group !== group) return false;
      if (!keyword) return true;
      return item.key.includes(keyword) || item.label.includes(keyword) || (item.description ?? '').includes(keyword);
    });
    const { page, page_size } = queryPage(url);
    const start = (page - 1) * page_size;
    const result: Page<SystemOption> = {
      items: filtered.slice(start, start + page_size).map((item) => structuredClone(item)),
      total: filtered.length,
      page,
      page_size,
    };
    return okV1(result);
  }),

  http.post(`${v1Base}/settings/options`, async ({ request }) => {
    const auth = requirePermission(request, 'system:settings:update');
    if ('response' in auth) return auth.response;
    const body = normalize((await request.json()) as SystemOptionWrite);
    const invalid = writeValid(body);
    if (invalid) return failV1(422, 'VALIDATION_FAILED', invalid);
    if (options.some((item) => item.key === body.key)) {
      return failV1(422, 'VALIDATION_FAILED', '这个配置键已经存在', { key: ['这个配置键已经存在'] });
    }
    optionSeq += 1;
    const created: SystemOption = {
      id: `option-custom-${optionSeq}`,
      ...body,
      is_system: false,
      status: 'enabled',
      update_time: new Date().toISOString(),
    };
    options.unshift(created);
    return okV1(structuredClone(created), { status: 201 });
  }),

  http.put(`${v1Base}/settings/options/:optionId`, async ({ request, params }) => {
    const auth = requirePermission(request, 'system:settings:update');
    if ('response' in auth) return auth.response;
    const index = options.findIndex((item) => item.id === params.optionId);
    if (index < 0) return failV1(404, 'SYSTEM_OPTION_NOT_FOUND', '配置项不存在');
    const current = options[index];
    const body = normalize((await request.json()) as SystemOptionWrite);
    const invalid = writeValid(body);
    if (invalid) return failV1(422, 'VALIDATION_FAILED', invalid);
    if (options.some((item) => item.id !== current.id && item.key === body.key)) {
      return failV1(422, 'VALIDATION_FAILED', '这个配置键已经存在', { key: ['这个配置键已经存在'] });
    }
    options[index] = touch({
      ...current,
      ...body,
      key: current.is_system ? current.key : body.key,
      group: current.is_system ? current.group : body.group,
    });
    return okV1(structuredClone(options[index]));
  }),

  http.put(`${v1Base}/settings/options/:optionId/status`, async ({ request, params }) => {
    const auth = requirePermission(request, 'system:settings:update');
    if ('response' in auth) return auth.response;
    const item = options.find((entry) => entry.id === params.optionId);
    if (!item) return failV1(404, 'SYSTEM_OPTION_NOT_FOUND', '配置项不存在');
    const body = (await request.json()) as { status?: SystemOption['status'] };
    if (body.status !== 'enabled' && body.status !== 'disabled') {
      return failV1(422, 'VALIDATION_FAILED', '状态不正确');
    }
    item.status = body.status;
    Object.assign(item, touch(item));
    return okV1(structuredClone(item));
  }),

  http.delete(`${v1Base}/settings/options/:optionId`, ({ request, params }) => {
    const auth = requirePermission(request, 'system:settings:update');
    if ('response' in auth) return auth.response;
    const item = options.find((entry) => entry.id === params.optionId);
    if (!item) return failV1(404, 'SYSTEM_OPTION_NOT_FOUND', '配置项不存在');
    if (item.is_system) return failV1(422, 'SYSTEM_OPTION_LOCKED', '内置配置项不能删除，可以停用');
    options = options.filter((entry) => entry.id !== item.id);
    return okV1({});
  }),
] satisfies HttpHandler[];
