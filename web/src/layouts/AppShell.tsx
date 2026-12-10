import { Layout, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';

import { getMyMenus, MY_MENUS_QUERY_KEY } from '@/api/v1/me';
import { AppLogo } from '@/components/layout/AppLogo';
import { BackToTop } from '@/components/layout/BackToTop';
import { GlobalMount } from '@/components/layout/GlobalMount';
import { useGlobalUi } from '@/components/layout/globalUi';
import { HeaderBar } from '@/components/layout/HeaderBar';
import { PageContent } from '@/components/layout/PageContent';
import { SidebarMenu } from '@/components/layout/SidebarMenu';
import { WorkTabs } from '@/components/layout/WorkTabs';
import { GlobalLoading } from '@/components/GlobalLoading';
import { env } from '@/config/env';
import { useVisitReport } from '@/hooks/useVisitReport';
import { useLayoutSettings } from '@/stores/layout';
import { AnnouncementPopup } from './AnnouncementPopup';

const SIDER_WIDTH = 240;
const SIDER_COLLAPSED_WIDTH = 60;

const siderStyle = {
  width: SIDER_WIDTH,
  backgroundColor: 'var(--semi-color-bg-1)',
  borderRight: '1px solid var(--semi-color-border)',
  transition: 'width 0.2s',
} as const;

/**
 * 登录后的产品壳固定为左侧菜单 + 顶栏。布局演示和设置入口不作为
 * 日常使用界面；多页签仍按既有偏好默认关闭。
 */
export function AppShell() {
  const { sidebarCollapsed: collapsed } = useLayoutSettings();
  const { tabsEnabled } = useGlobalUi();

  const menus = useQuery({
    queryKey: MY_MENUS_QUERY_KEY,
    queryFn: getMyMenus,
    staleTime: 60_000,
  });

  // 页面访问上报供工作台最近访问统计使用；失败在 hook 内静默处理。
  useVisitReport(menus.data?.items);

  return (
    <Layout className="min-h-screen" hasSider>
      <GlobalLoading />
      <Layout.Sider
        className="flex flex-col"
        style={{ ...siderStyle, width: collapsed ? SIDER_COLLAPSED_WIDTH : SIDER_WIDTH }}
      >
        <AppLogo collapsed={collapsed} />
        <SidebarMenu />
      </Layout.Sider>

      <Layout style={{ backgroundColor: 'var(--semi-color-bg-0)' }}>
        <HeaderBar />
        {tabsEnabled ? <WorkTabs /> : null}
        <Layout.Content className="p-6">
          <PageContent />
        </Layout.Content>
        <Layout.Footer className="flex items-center justify-center py-4">
          <Typography.Text type="tertiary" size="small">
            {env.copyright}
          </Typography.Text>
        </Layout.Footer>
        <BackToTop />
      </Layout>

      <GlobalMount />
      <AnnouncementPopup />
    </Layout>
  );
}
