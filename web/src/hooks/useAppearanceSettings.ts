import { useQuery, type UseQueryResult } from '@tanstack/react-query';

import { getAppearanceSettings, type AppearanceSettings } from '@/api/v1/systemSettings';

export const APPEARANCE_SETTINGS_QUERY_KEY = ['v1', 'settings-appearance'] as const;

/** 外观设置全局读取；失败时调用方回退到构建期名称和图标。 */
export function useAppearanceSettings(): UseQueryResult<AppearanceSettings> {
  return useQuery({
    queryKey: APPEARANCE_SETTINGS_QUERY_KEY,
    queryFn: getAppearanceSettings,
    staleTime: 60_000,
    retry: 1,
  });
}
