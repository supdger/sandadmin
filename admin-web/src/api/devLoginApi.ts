// 开发免登录整条只服务开发构建；生产构建不得把它编进产物。
import { apiGet, apiPost } from '@/lib/apiClient';
import { setToken } from '@/lib/authToken';

export interface DevLoginAvailability {
  available: boolean;
  username?: string;
}

export async function getDevLoginAvailable(): Promise<DevLoginAvailability> {
  return apiGet<DevLoginAvailability>('/auth/dev-login/available');
}

export async function devLogin(): Promise<void> {
  const data = await apiPost<{ access_token: string }>('/auth/dev-login');
  setToken(data.access_token);
}
