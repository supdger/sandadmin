import { adminGet, adminPut } from '@/lib/adminClient';

/**
 * 外观与基础信息设置。本批契约由 mock 承载：读取走专用的
 * `/settings/appearance`，保存复用 1a 已放行的 `PUT /params` 通道，
 * 键名固定为 `appearance_*` 三个；真实接口契约定稿后以 openapi.yaml 为准。
 */
export interface AppearanceSettings {
  /** 系统标志的 data URL；空串表示未设置。 */
  logo: string;
  system_name: string;
  welcome_message: string;
  update_time: string;
}

export type AppearanceDraft = Pick<AppearanceSettings, 'logo' | 'system_name' | 'welcome_message'>;

export function getAppearanceSettings(): Promise<AppearanceSettings> {
  return adminGet<AppearanceSettings>('/settings/appearance');
}

export function saveAppearanceSettings(draft: AppearanceDraft): Promise<AppearanceSettings> {
  return adminPut<AppearanceSettings>('/params', {
    values: {
      appearance_logo: draft.logo,
      appearance_system_name: draft.system_name,
      appearance_welcome_message: draft.welcome_message,
    },
  });
}
