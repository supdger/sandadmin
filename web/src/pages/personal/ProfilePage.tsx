import { Banner, Tabs } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';

import { PageHeader } from '@/components/PageHeader';
import { ProfileBasicTab } from './ProfileBasicTab';
import { ProfileSecurityTab } from './ProfileSecurityTab';

// 登录设备接口还没接上，页签先不放出来，避免点进去永远报错。
const TAB_KEYS = ['basic', 'security'] as const;
type TabKey = (typeof TAB_KEYS)[number];

function isTabKey(value: string | null): value is TabKey {
  return TAB_KEYS.includes(value as TabKey);
}

/** 个人中心只读展示本人资料；当前页签同步到 ?tab=，直接链接可以落到对应页签。 */
export function ProfilePage() {
  const { t } = useTranslation('profile');
  const [searchParams, setSearchParams] = useSearchParams();
  const tabParam = searchParams.get('tab');
  const activeTab: TabKey = isTabKey(tabParam) ? tabParam : 'basic';

  const handleTabChange = (key: string) => {
    if (key === activeTab || !isTabKey(key)) {
      return;
    }
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev);
        next.set('tab', key);
        return next;
      },
      { replace: true },
    );
  };

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('title')} subtitle={t('subtitle')} />
      <Banner
        type="info"
        fullMode={false}
        closeIcon={null}
        title={t('cancellation.title')}
        description={t('cancellation.description')}
      />
      <Tabs
        tabPosition="left"
        activeKey={activeTab}
        onChange={handleTabChange}
        tabBarStyle={{ minWidth: 160 }}
      >
        <Tabs.TabPane itemKey="basic" tab={t('tabs.basic')}>
          <ProfileBasicTab />
        </Tabs.TabPane>
        <Tabs.TabPane itemKey="security" tab={t('tabs.security')}>
          <ProfileSecurityTab />
        </Tabs.TabPane>
      </Tabs>
    </div>
  );
}
