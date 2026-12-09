import { http, type HttpHandler } from 'msw';

import type { AppearanceDraft, AppearanceSettings } from '@/api/v1/systemSettings';
import { failV1, okV1, requirePermission, requireUser, v1Base } from './_v1';
import { MOCK_IMAGE_PNG_URL } from './data';

const TEXT_MAX_LENGTH = 80;

const initialAppearance: AppearanceSettings = {
  logo_file_id: null,
  logo_url: null,
  system_name: 'SandAdmin',
  welcome_message: '欢迎使用 SandAdmin 管理后台',
  update_time: '2026-11-30T09:00:00',
};

let appearance: AppearanceSettings = structuredClone(initialAppearance);

/** 测试之间恢复初始设置，避免保存用例污染后续断言。 */
export function resetAppearanceMock(): void {
  appearance = structuredClone(initialAppearance);
}

function invalidDraft(body: AppearanceDraft): string | null {
  if (!body.system_name?.trim() || !body.welcome_message?.trim()) return '系统名称和欢迎语不能为空';
  if (body.system_name.length > TEXT_MAX_LENGTH || body.welcome_message.length > TEXT_MAX_LENGTH) {
    return '系统名称和欢迎语不能超过 80 个字';
  }
  return null;
}

export default [
  http.get(`${v1Base}/settings/appearance`, ({ request }) => {
    const auth = requireUser(request);
    if ('response' in auth) return auth.response;
    return okV1(structuredClone(appearance));
  }),

  http.put(`${v1Base}/settings/appearance`, async ({ request }) => {
    const auth = requirePermission(request, 'system:settings:update');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as AppearanceDraft;
    const invalid = invalidDraft(body);
    if (invalid) {
      return failV1(422, 'VALIDATION_FAILED', invalid, {
        system_name: body.system_name?.trim() ? [] : ['系统名称不能为空'],
        welcome_message: body.welcome_message?.trim() ? [] : ['欢迎语不能为空'],
      });
    }
    appearance = {
      logo_file_id: body.logo_file_id,
      // mock 的下载接口依赖请求头令牌，<img> 直链带不上；预览用与同一段 PNG 字节一致的数据地址。
      logo_url: body.logo_file_id ? MOCK_IMAGE_PNG_URL : null,
      system_name: body.system_name.trim(),
      welcome_message: body.welcome_message.trim(),
      update_time: new Date().toISOString(),
    };
    return okV1(structuredClone(appearance));
  }),
] satisfies HttpHandler[];
