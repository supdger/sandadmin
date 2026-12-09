import { Avatar, Card, Descriptions, Skeleton, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { getMyProfile } from '@/api/v1/profile';
import { ErrorState } from '@/components/ErrorState';
import { isAdminForbidden } from '@/lib/adminError';

const PROFILE_QUERY_KEY = ['me', 'profile'] as const;

function displayText(value: string | null | undefined, empty: string): string {
  return value && value.trim() !== '' ? value : empty;
}

/** 基本资料只读展示，不在此处变更账号资料。 */
export function ProfileBasicTab() {
  const { t } = useTranslation('profile');
  const profile = useQuery({ queryKey: PROFILE_QUERY_KEY, queryFn: getMyProfile });

  if (profile.isPending) {
    return (
      <Card style={{ maxWidth: 640 }}>
        <Skeleton loading placeholder={<Skeleton.Paragraph rows={6} />}>
          <div />
        </Skeleton>
      </Card>
    );
  }

  if (profile.isError || !profile.data) {
    return <ErrorState kind={isAdminForbidden(profile.error) ? '403' : 'error'} error={profile.error} onRetry={() => void profile.refetch()} />;
  }

  const data = profile.data;
  const empty = t('basic.empty');
  const avatarName = displayText(data.nickname, data.username ?? '');

  return (
    <div className="flex max-w-3xl flex-col gap-4">
      <Card title={t('basic.profileTitle')}>
        <Descriptions size="small">
          <Descriptions.Item itemKey={t('basic.avatar')}>
            <Avatar size="large" src={data.avatar ?? undefined} alt={avatarName}>
              {avatarName.slice(0, 1)}
            </Avatar>
          </Descriptions.Item>
          <Descriptions.Item itemKey={t('basic.nickname')}>
            {displayText(data.nickname, empty)}
          </Descriptions.Item>
          <Descriptions.Item itemKey={t('basic.phone')}>
            {displayText(data.phone, empty)}
          </Descriptions.Item>
          <Descriptions.Item itemKey={t('basic.email')}>
            {displayText(data.email, empty)}
          </Descriptions.Item>
        </Descriptions>
        <Typography.Text type="tertiary" size="small">
          {t('basic.readOnlyNotice')}
        </Typography.Text>
      </Card>

      <Card title={t('basic.readOnlyTitle')}>
        <Descriptions size="small">
          <Descriptions.Item itemKey={t('basic.username')}>
            {displayText(data.username, t('basic.usernameEmpty'))}
          </Descriptions.Item>
          <Descriptions.Item itemKey={t('basic.dept')}>
            {displayText(data.dept_name, t('basic.deptEmpty'))}
          </Descriptions.Item>
          <Descriptions.Item itemKey={t('basic.post')}>
            {displayText(data.post_name, t('basic.postEmpty'))}
          </Descriptions.Item>
          <Descriptions.Item itemKey={t('basic.role')}>
            {data.role_names.length > 0 ? data.role_names.join('、') : t('basic.roleEmpty')}
          </Descriptions.Item>
        </Descriptions>
        <Typography.Text type="tertiary" size="small">
          {t('basic.managedNotice')}
        </Typography.Text>
      </Card>
    </div>
  );
}
