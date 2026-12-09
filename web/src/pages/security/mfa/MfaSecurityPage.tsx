import { useState } from 'react';

import { Button, Card, Descriptions, Modal, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';

import {
  disableMfa,
  getMfaStatus,
  MFA_STATUS_QUERY_KEY,
  replaceRecoveryCodes,
} from '@/api/v1/security';
import { AdminErrorNotice } from '@/components/AdminErrorNotice';
import { Loading } from '@/components/Loading';
import { PageHeader } from '@/components/PageHeader';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { MfaEnrollmentModal } from '../components/MfaEnrollmentModal';

/** 个人安全页的双因素区：状态、绑定、恢复码重置与解绑。 */
export function MfaSecurityPage() {
  const { t } = useTranslation('security');
  const queryClient = useQueryClient();
  const [searchParams, setSearchParams] = useSearchParams();
  const [enrollOpen, setEnrollOpen] = useState(false);
  const [rotatedCodes, setRotatedCodes] = useState<string[]>([]);

  const status = useQuery({ queryKey: MFA_STATUS_QUERY_KEY, queryFn: getMfaStatus, retry: false });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: MFA_STATUS_QUERY_KEY });
  };

  const rotate = useMutation({
    mutationFn: replaceRecoveryCodes,
    onSuccess: (result) => {
      setRotatedCodes(result.recovery_codes);
      Toast.success(t('mfa.rotateSuccess'));
      refresh();
    },
    onError: (error) => {
      Toast.error(adminErrorMessage(error, t('mfa.actionFailed')));
    },
  });

  const disable = useMutation({
    mutationFn: disableMfa,
    onSuccess: () => {
      Toast.success(t('mfa.disableSuccess'));
      refresh();
    },
    onError: (error) => {
      Toast.error(adminErrorMessage(error, t('mfa.actionFailed')));
    },
  });

  const enrollmentRequired = searchParams.get('enroll') === 'required';

  const closeEnroll = () => {
    setEnrollOpen(false);
    if (searchParams.get('enroll') !== null) {
      const next = new URLSearchParams(searchParams);
      next.delete('enroll');
      setSearchParams(next, { replace: true });
    }
  };

  const confirmDisable = () => {
    confirmDanger({
      title: t('mfa.disableConfirmTitle'),
      content: t('mfa.disableConfirmBody'),
      okText: t('mfa.disable'),
      cancelText: t('common:actions.cancel'),
      onOk: () => disable.mutate(),
    });
  };

  if (status.isPending) {
    return <Loading fullPage />;
  }
  if (status.isError) {
    return (
      <div className="flex flex-col gap-4">
        <PageHeader title={t('page.title')} subtitle={t('page.subtitle')} />
        <AdminErrorNotice error={status.error} onRetry={() => void status.refetch()} />
      </div>
    );
  }

  const data = status.data;
  const enabled = data.enabled;
  const requiredText = data.required
    ? data.required_reason === 'admin'
      ? t('mfa.requiredAdmin')
      : t('mfa.requiredRole')
    : t('mfa.notRequired');

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('page.title')} subtitle={t('page.subtitle')} />
      {enrollmentRequired || data.must_enroll_mfa ? (
        <Card>
          <Typography.Text type="warning">{t('mfa.mustEnrollHint')}</Typography.Text>
        </Card>
      ) : null}
      <Card>
        <div className="flex flex-col gap-4">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <div>
              <Typography.Title heading={6} style={{ margin: 0 }}>
                {t('mfa.title')}
              </Typography.Title>
              <Typography.Text type="secondary">{t('mfa.description')}</Typography.Text>
            </div>
            <Tag color={enabled ? 'green' : 'orange'}>{enabled ? t('mfa.enabled') : t('mfa.disabled')}</Tag>
          </div>
          <Descriptions
            data={[
              { key: t('mfa.statusLabel'), value: enabled ? t('mfa.enabled') : t('mfa.disabled') },
              { key: t('mfa.requiredLabel'), value: requiredText },
              { key: t('mfa.recoveryLeft'), value: String(data.recovery_codes_left) },
            ]}
          />
          <div className="flex flex-wrap gap-2">
            {!enabled ? (
              <Button type="primary" theme="solid" onClick={() => setEnrollOpen(true)}>
                {t('mfa.bind')}
              </Button>
            ) : (
              <>
                <Button onClick={() => rotate.mutate()} loading={rotate.isPending}>
                  {t('mfa.rotate')}
                </Button>
                <Button type="danger" theme="light" onClick={confirmDisable} loading={disable.isPending}>
                  {t('mfa.disable')}
                </Button>
              </>
            )}
          </div>
        </div>
      </Card>
      <MfaEnrollmentModal visible={enrollOpen || enrollmentRequired} onClose={closeEnroll} onEnabled={refresh} />
      <Modal
        visible={rotatedCodes.length > 0}
        title={t('mfa.recoveryTitle')}
        footer={null}
        onCancel={() => setRotatedCodes([])}
        maskClosable={false}
      >
        <div className="flex flex-col gap-4">
          <Typography.Text type="warning">{t('mfa.recoveryHint')}</Typography.Text>
          <div className="grid grid-cols-2 gap-2 rounded border border-solid border-gray-200 p-3 font-mono text-sm">
            {rotatedCodes.map((code) => (
              <span key={code}>{code}</span>
            ))}
          </div>
          <div className="flex justify-end">
            <Button type="primary" theme="solid" onClick={() => setRotatedCodes([])}>
              {t('mfa.recoveryDone')}
            </Button>
          </div>
        </div>
      </Modal>
    </div>
  );
}
