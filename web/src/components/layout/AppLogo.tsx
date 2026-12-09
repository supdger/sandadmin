import { Typography } from '@douyinfe/semi-ui';

import { SvgIcon } from '@/components/SvgIcon';
import { env } from '@/config/env';
import { useAppearanceSettings } from '@/hooks/useAppearanceSettings';

export interface AppLogoProps {
  /** 折叠态只显图标。 */
  collapsed?: boolean;
}

/** 系统 Logo：优先用外观设置；未设置或读取失败时回退到构建期配置。 */
export function AppLogo({ collapsed = false }: AppLogoProps) {
  const appearance = useAppearanceSettings();
  const systemName = appearance.data?.system_name || env.appName;
  const logoUrl = appearance.data?.logo_url || env.appLogo;

  return (
    <div className="flex h-14 shrink-0 items-center gap-2 px-4">
      {logoUrl ? (
        <img src={logoUrl} alt={systemName} className="h-7 w-7 shrink-0" />
      ) : (
        <SvgIcon name="layers" size="large" />
      )}
      {collapsed ? null : (
        <Typography.Title heading={6} ellipsis={{ showTooltip: true }} style={{ margin: 0 }}>
          {systemName}
        </Typography.Title>
      )}
    </div>
  );
}
