import { useState } from 'react';

import { Button, Card, Descriptions, Skeleton, Tag, Typography } from '@douyinfe/semi-ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { PasswordChangeModal } from '@/components/PasswordChangeModal';
import { MfaCodeModal } from '@/components/MfaCodeModal';
import { MfaEnrollmentModal } from '@/components/MfaEnrollmentModal';
import { getMyProfile } from '@/api/v1/profile';
import { getMfaStatus, MFA_STATUS_QUERY_KEY } from '@/api/v1/security';
import { ErrorState } from '@/components/ErrorState';
import { formatDate } from './relativeTime';

const PROFILE_QUERY_KEY = ['me', 'profile'] as const;

/** 账号安全 tab：密码维护 + 双因素绑定状态与恢复码管理。 */
export function ProfileSecurityTab() {
  const { t } = useTranslation('profile');
  const { t: ts } = useTranslation('security');
  const queryClient = useQueryClient();
  const profile = useQuery({ queryKey: PROFILE_QUERY_KEY, queryFn: getMyProfile });
  const mfa = useQuery({ queryKey: MFA_STATUS_QUERY_KEY, queryFn: getMfaStatus });
  const [modalOpen, setModalOpen] = useState(false);
  const [enrollOpen, setEnrollOpen] = useState(false);
  const [codeAction, setCodeAction] = useState<'regenerate' | 'disable' | null>(null);

  if (profile.isPending || mfa.isPending) {
    return (
      <Card style={{ maxWidth: 560 }}>
        <Skeleton loading placeholder={<Skeleton.Paragraph rows={2} />}>
          <div />
        </Skeleton>
      </Card>
    );
  }
  if (profile.isError || !profile.data) {
    return <ErrorState kind="error" error={profile.error} onRetry={() => void profile.refetch()} />;
  }
  if (mfa.isError || !mfa.data) {
    return <ErrorState kind="error" error={mfa.error} onRetry={() => void mfa.refetch()} />;
  }

  const refreshMfa = () => {
    void queryClient.invalidateQueries({ queryKey: MFA_STATUS_QUERY_KEY });
  };
  const statusText = mfa.data.enabled ? ts('mfa.statusOn') : ts('mfa.statusOff');
  const requiredText = mfa.data.required_reason === 'admin'
    ? ts('mfa.requiredAdmin')
    : mfa.data.required_reason === 'role'
      ? ts('mfa.requiredRole')
      : null;

  return (
    <div className="flex flex-col gap-4">
      <Card style={{ maxWidth: 560 }}>
        <div className="flex items-center justify-between gap-4">
          <Descriptions
            size="small"
            data={[
              {
                key: t('security.passwordLabel'),
                value: profile.data.password_changed_time
                  ? t('security.passwordValue', { time: formatDate(profile.data.password_changed_time) })
                  : '—',
              },
            ]}
          />
          <Button type="primary" theme="solid" onClick={() => setModalOpen(true)}>
            {t('security.changePassword')}
          </Button>
        </div>
        <Typography.Text type="tertiary" size="small">
          {t('security.contactAdmin')}
        </Typography.Text>
        <PasswordChangeModal visible={modalOpen} onClose={() => setModalOpen(false)} />
      </Card>

      <Card style={{ maxWidth: 560 }}>
        <div className="flex items-center justify-between gap-4">
          <Descriptions
            size="small"
            data={[
              {
                key: ts('mfa.title'),
                value: (
                  <span className="flex items-center gap-2">
                    <Tag color={mfa.data.enabled ? 'green' : 'grey'}>{statusText}</Tag>
                    {mfa.data.required ? (
                      <Typography.Text type="warning" size="small">
                        {ts('mfa.statusRequired')}
                      </Typography.Text>
                    ) : null}
                  </span>
                ),
              },
              {
                key: ts('mfa.recoveryCodes'),
                value: mfa.data.enabled ? ts('mfa.recoveryRemaining', { count: mfa.data.recovery_codes_left }) : '—',
              },
            ]}
          />
          {mfa.data.enabled ? (
            <div className="flex gap-2">
              <Button onClick={() => setCodeAction('regenerate')}>{ts('mfa.regenerate')}</Button>
              {!mfa.data.required ? (
                <Button type="danger" onClick={() => setCodeAction('disable')}>
                  {ts('mfa.close')}
                </Button>
              ) : null}
            </div>
          ) : (
            <Button type="primary" theme="solid" onClick={() => setEnrollOpen(true)}>
              {ts('mfa.bind')}
            </Button>
          )}
        </div>
        {requiredText !== null ? (
          <Typography.Text type="tertiary" size="small">
            {requiredText}
          </Typography.Text>
        ) : null}
      </Card>

      {enrollOpen ? (
        <MfaEnrollmentModal
          visible
          onClose={() => setEnrollOpen(false)}
          onEnabled={refreshMfa}
        />
      ) : null}
      {codeAction !== null ? (
        <MfaCodeModal
          visible
          action={codeAction}
          onClose={() => setCodeAction(null)}
          onDone={refreshMfa}
        />
      ) : null}
    </div>
  );
}
