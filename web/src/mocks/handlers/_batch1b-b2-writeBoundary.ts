import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { AppearanceSettings } from '@/api/v1/systemSettings';
import { failV1, okV1, requirePermission, v1Base } from './_v1';
import { isRecord, readStorageJson, removeStorage, writeStorageJson } from './_mockStorage';
import { registerV1Resetter } from './_v1data';

/*
 * 第一批 b2 写边界声明：写通道仍只有 1a 放行的 `PUT /params`（1a 边界排最前，本文件不越过它）。
 * `values` 的键全部属于 `appearance_*` 集合时由本文件接管保存，其余返回 undefined 落回 1a
 * `adminParams`；读取走专用的 `GET /settings/appearance`，不受写边界限制。
 */
const STORAGE_KEY = 'sandadmin.mock.v1.settingsAppearance';
const APPEARANCE_PARAM_KEYS = new Set([
  'appearance_logo',
  'appearance_system_name',
  'appearance_welcome_message',
]);
const LOGO_PREFIXES = ['data:image/png;base64,', 'data:image/jpeg;base64,', 'data:image/webp;base64,'];
// data URL 约 4/3 膨胀；400k 字符约等于 300KB 图片，远低于 localStorage 量级。
const LOGO_MAX_LENGTH = 400_000;
const TEXT_MAX_LENGTH = 80;
const T0 = '2026-01-05T09:30:00+08:00';

const seedSettings: AppearanceSettings = {
  logo: '',
  system_name: 'SandAdmin 后台',
  welcome_message: '欢迎回来，先处理待办和安全提醒。',
  update_time: T0,
};

let mockSettings: AppearanceSettings = structuredClone(seedSettings);

function validLogo(value: unknown): value is string {
  if (value === '') return true;
  return (
    typeof value === 'string' &&
    value.length <= LOGO_MAX_LENGTH &&
    LOGO_PREFIXES.some((prefix) => value.startsWith(prefix))
  );
}

function validText(value: unknown): value is string {
  return typeof value === 'string' && value.trim().length > 0 && value.length <= TEXT_MAX_LENGTH;
}

function isSettingsRecord(value: unknown): value is AppearanceSettings {
  if (!isRecord(value)) return false;
  return (
    validLogo(value.logo) &&
    validText(value.system_name) &&
    validText(value.welcome_message) &&
    typeof value.update_time === 'string'
  );
}

function hydrateSettings(): void {
  const stored = readStorageJson(STORAGE_KEY);
  mockSettings = isSettingsRecord(stored) ? { ...stored } : structuredClone(seedSettings);
}

function resetSettings(): void {
  removeStorage(STORAGE_KEY);
  mockSettings = structuredClone(seedSettings);
}

hydrateSettings();
registerV1Resetter(resetSettings);

export default [
  http.get(`${v1Base}/settings/appearance`, ({ request }) => {
    const auth = requirePermission(request, 'system:param:index');
    if ('response' in auth) return auth.response;
    return okV1({ ...mockSettings });
  }),

  http.put(`${v1Base}/params`, async ({ request }) => {
    // 克隆读 body：键不属于外观集合时原请求还要落回 1a 参数处理器再读一次。
    let body: unknown;
    try {
      body = await request.clone().json();
    } catch {
      return undefined;
    }
    if (!isRecord(body) || !isRecord(body.values)) return undefined;
    const keys = Object.keys(body.values);
    if (keys.length === 0 || !keys.every((key) => APPEARANCE_PARAM_KEYS.has(key))) {
      return undefined;
    }

    const auth = requirePermission(request, 'system:param:update');
    if ('response' in auth) return auth.response;
    const values = body.values;

    const invalidFields: Record<string, string[]> = {};
    if (!validText(values.appearance_system_name)) {
      invalidFields.appearance_system_name = ['名称不能为空，最长 80 个字'];
    }
    if (!validText(values.appearance_welcome_message)) {
      invalidFields.appearance_welcome_message = ['欢迎语不能为空，最长 80 个字'];
    }
    if (Object.keys(invalidFields).length > 0) {
      return failV1(422, 'VALIDATION_FAILED', '提交的内容有误，请检查后重试', invalidFields);
    }
    if (!validLogo(values.appearance_logo)) {
      return failV1(422, 'VALIDATION_FAILED', '提交的内容有误，请检查后重试', {
        appearance_logo: ['标志图片格式或大小不符合要求'],
      });
    }

    mockSettings = {
      logo: values.appearance_logo as string,
      system_name: (values.appearance_system_name as string).trim(),
      welcome_message: (values.appearance_welcome_message as string).trim(),
      update_time: new Date().toISOString(),
    };
    writeStorageJson(STORAGE_KEY, mockSettings);
    return okV1({ ...mockSettings });
  }),
] satisfies HttpHandler[];
