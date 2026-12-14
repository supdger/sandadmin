import { Card, Descriptions, Skeleton, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { getMyProfile } from '@/api/v1/profile';
import { ErrorState } from '@/components/ErrorState';
import { isAdminForbidden } from '@/lib/adminError';
import { formatDate } from './relativeTime';

const PROFILE_QUERY_KEY = ['me', 'profile'] as const;

/** 账号安全状态只读展示，不在此处修改密码。 */
export function ProfileSecurityTab() {
  const { t } = useTranslation('profile');
  const profile = useQuery({ queryKey: PROFILE_QUERY_KEY, queryFn: getMyProfile });

  if (profile.isPending) {
    return (
      <Card style={{ maxWidth: 560 }}>
        <Skeleton loading placeholder={<Skeleton.Paragraph rows={2} />}>
          <div />
        </Skeleton>
      </Card>
    );
  }
  if (profile.isError || !profile.data) {
    return <ErrorState kind={isAdminForbidden(profile.error) ? '403' : 'error'} error={profile.error} onRetry={() => void profile.refetch()} />;
  }

  return (
    <Card style={{ maxWidth: 560 }}>
      <Descriptions size="small">
        <Descriptions.Item itemKey={t('security.passwordLabel')}>
          {profile.data.password_changed_time
            ? t('security.passwordValue', { time: formatDate(profile.data.password_changed_time) })
            : '—'}
        </Descriptions.Item>
      </Descriptions>
      <div className="flex flex-col gap-1 pt-3">
        <Typography.Text type="tertiary" size="small">
          {t('security.readOnlyNotice')}
        </Typography.Text>
        <Typography.Text type="tertiary" size="small">
          {t('security.contactAdmin')}
        </Typography.Text>
      </div>
    </Card>
  );
}
