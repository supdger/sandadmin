import { useEffect, useMemo } from 'react';

import { Select, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { useMe } from '@/hooks/useMe';
import { getCurrentOrgId, setCurrentOrgId } from '@/lib/orgContext';
import { resolveCurrentOrgId, resolveOrganizations } from './orgContextOptions';

/**
 * 顶部组织切换器。切换后重置前端查询缓存，避免旧组织数据串页；
 * 随后的 /me 与 /me/menus 会带新 X-Org-Id 自动重新拉取。
 */
export function OrgSwitcher() {
  const { t } = useTranslation('iam');
  const queryClient = useQueryClient();
  const me = useMe();
  const organizations = useMemo(() => resolveOrganizations(me.data), [me.data]);
  const activeOrgId = resolveCurrentOrgId(me.data, getCurrentOrgId());

  useEffect(() => {
    if (activeOrgId !== null && activeOrgId !== getCurrentOrgId()) {
      setCurrentOrgId(activeOrgId);
    }
  }, [activeOrgId]);

  if (organizations.length === 0) {
    return null;
  }

  if (organizations.length === 1) {
    return (
      <Tag color="blue" size="small" aria-label={t('org.current')}>
        {organizations[0].org_name}
      </Tag>
    );
  }

  const handleSwitch = (value: unknown) => {
    if (typeof value !== 'string' || value === activeOrgId) {
      return;
    }
    setCurrentOrgId(value);
    void queryClient.resetQueries();
    Toast.success(t('org.switched', { name: organizations.find((org) => org.org_id === value)?.org_name ?? value }));
  };

  return (
    <div className="flex items-center gap-1" data-testid="org-switcher">
      <Typography.Text type="tertiary" size="small">
        {t('org.label')}
      </Typography.Text>
      <Select
        size="small"
        value={activeOrgId ?? undefined}
        optionList={organizations.map((org) => ({ value: org.org_id, label: org.org_name }))}
        onChange={handleSwitch}
        style={{ width: 160 }}
        aria-label={t('org.switcher')}
      />
    </div>
  );
}
