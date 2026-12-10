import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { SystemParam, SystemParamValue } from '@/api/v1/systemParams';
import { failV1, okV1, requirePermission, v1Base } from './_v1';
import { isRecord, readStorageJson, removeStorage, replaceArray, writeStorageJson } from './_mockStorage';
import { registerV1Resetter } from './_v1data';

const PARAM_STORAGE_KEY = 'sandadmin.mock.v1.params';
const ORDINARY_PARAM_KEYS = new Set(['system_display_name', 'workspace_notice', 'default_page_size']);
const T0 = '2026-01-05T09:30:00+08:00';

const seedParams: SystemParam[] = [
  {
    key: 'system_display_name',
    name: '系统显示名称',
    description: '展示在浏览器标题和后台左上角的名称',
    input_kind: 'text',
    value: 'SandAdmin 后台',
    update_time: T0,
  },
  {
    key: 'workspace_notice',
    name: '工作台提示语',
    description: '给企业 IT 同事看的一句日常提示',
    input_kind: 'text',
    value: '先处理账号和安全提醒，再查看系统运行状态。',
    update_time: T0,
  },
  {
    key: 'default_page_size',
    name: '列表默认每页条数',
    description: '普通列表第一次打开时每页显示多少条',
    input_kind: 'number',
    value: 20,
    min: 10,
    max: 100,
    unit: '条',
    update_time: T0,
  },
];

const mockParams: SystemParam[] = [];

function isParamRecord(value: unknown): value is SystemParam {
  if (!isRecord(value)) return false;
  return (
    typeof value.key === 'string' &&
    typeof value.name === 'string' &&
    typeof value.description === 'string' &&
    (value.input_kind === 'text' || value.input_kind === 'number') &&
    (typeof value.value === 'string' || typeof value.value === 'number') &&
    typeof value.update_time === 'string'
  );
}

/** 模块加载时执行一次；测试改写持久化存储后可再次调用复验 hydration 行为。 */
export function hydrateParams(): void {
  const stored = readStorageJson(PARAM_STORAGE_KEY);
  // 显式持久化的空数组就是空列表（验收空态用），不再把种子补回去。
  if (Array.isArray(stored) && stored.length === 0) {
    replaceArray(mockParams, []);
    return;
  }
  const storedByKey = new Map<string, SystemParam>();
  if (Array.isArray(stored)) {
    for (const item of stored) {
      if (isParamRecord(item) && ORDINARY_PARAM_KEYS.has(item.key)) {
        storedByKey.set(item.key, item);
      }
    }
  }
  // 种子之外新增的 key 以后进种子也能跟上；持久化值覆盖同名种子值。
  replaceArray(
    mockParams,
    seedParams.map((seed) => {
      const persisted = storedByKey.get(seed.key);
      return persisted
        ? { ...seed, value: persisted.value, update_time: persisted.update_time }
        : structuredClone(seed);
    }),
  );
}

function persistParams(): void {
  writeStorageJson(PARAM_STORAGE_KEY, mockParams);
}

function resetParams(): void {
  removeStorage(PARAM_STORAGE_KEY);
  replaceArray(mockParams, seedParams);
}

function validValue(param: SystemParam, value: SystemParamValue): boolean {
  if (param.input_kind === 'number') {
    return (
      typeof value === 'number' &&
      Number.isFinite(value) &&
      value >= (param.min ?? Number.NEGATIVE_INFINITY) &&
      value <= (param.max ?? Number.POSITIVE_INFINITY)
    );
  }
  return typeof value === 'string' && value.trim().length > 0 && value.length <= 80;
}

hydrateParams();
registerV1Resetter(resetParams);

export default [
  http.get(`${v1Base}/params`, ({ request }) => {
    const auth = requirePermission(request, 'system:param:index');
    if ('response' in auth) return auth.response;
    return okV1({ items: mockParams.map((item) => ({ ...item })) });
  }),

  http.put(`${v1Base}/params`, async ({ request }) => {
    const auth = requirePermission(request, 'system:param:update');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as { values?: Record<string, SystemParamValue> };
    const values = body.values ?? {};
    const unsupported = Object.keys(values).filter((key) => !ORDINARY_PARAM_KEYS.has(key));
    if (unsupported.length > 0) {
      return failV1(422, 'VALIDATION_FAILED', '提交的内容有误，请检查后重试', {
        unsupported: [`这些参数当前不支持在页面保存：${unsupported.join('、')}`],
      });
    }
    const invalid = mockParams.find((param) => {
      const value = values[param.key];
      return value !== undefined && !validValue(param, value);
    });
    if (invalid) {
      return failV1(422, 'VALIDATION_FAILED', '提交的内容有误，请检查后重试', {
        [invalid.key]: ['这一项的值不符合要求'],
      });
    }
    const now = new Date().toISOString();
    for (const param of mockParams) {
      const value = values[param.key];
      if (value !== undefined) {
        param.value = param.input_kind === 'text' ? String(value).trim() : value;
        param.update_time = now;
      }
    }
    persistParams();
    return okV1({ items: mockParams.map((item) => ({ ...item })) });
  }),
] satisfies HttpHandler[];
