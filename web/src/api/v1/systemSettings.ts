import { adminGet, adminPut } from '@/lib/adminClient';
import type { Id } from './types';

/** 外观与基础信息设置。logo_url 由服务端给出可展示地址，前端不拼文件路径。 */
export interface AppearanceSettings {
  logo_file_id: Id | null;
  logo_url: string | null;
  system_name: string;
  welcome_message: string;
  update_time: string;
}

export interface AppearanceDraft {
  logo_file_id: Id | null;
  system_name: string;
  welcome_message: string;
}

export function getAppearanceSettings(): Promise<AppearanceSettings> {
  return adminGet<AppearanceSettings>('/settings/appearance');
}

export function saveAppearanceSettings(draft: AppearanceDraft): Promise<AppearanceSettings> {
  return adminPut<AppearanceSettings>('/settings/appearance', draft);
}
