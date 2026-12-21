import { adminGet, adminPut } from '@/lib/adminClient';

/** 账号级偏好；主题明暗仍按设备本地保存，不在这里。 */
export interface Preferences {
  theme: 'light' | 'dark' | 'system';
  density: 'standard' | 'compact';
  tabs_enabled: boolean;
  sider_open: boolean;
  locale: string;
  email_notify: boolean;
}

export function getPreferences(): Promise<Preferences> {
  return adminGet<Preferences>('/me/preferences');
}

export function putPreferences(p: Partial<Preferences>): Promise<Preferences> {
  return adminPut<Preferences>('/me/preferences', p);
}
