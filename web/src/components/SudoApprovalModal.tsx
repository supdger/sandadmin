import { useCallback, useEffect, useRef, useState } from 'react';

import { Button, Input, Modal, Spin, Toast, Typography } from '@douyinfe/semi-ui';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { getMfaStatus, MFA_STATUS_QUERY_KEY, verifySudo } from '@/api/v1/security';
import { AdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { eventBus } from '@/lib/eventBus';
import { registerSudoApprovalHandler } from '@/lib/sudoFlow';

interface PendingApproval {
  error: AdminApiError;
  resolve: (approved: boolean) => void;
}

/**
 * 全局唯一的 sudo 再验证弹窗。adminClient 遇到 SUDO_REQUIRED 时
 * 通过 sudoFlow 调到这里；验证成功后由 adminClient 重放原请求。
 */
export function SudoApprovalModal() {
  const { t } = useTranslation('security');
  const [pending, setPending] = useState<PendingApproval | null>(null);
  const pendingRef = useRef<PendingApproval | null>(null);
  const [password, setPassword] = useState('');
  const [code, setCode] = useState('');
  const [submitting, setSubmitting] = useState(false);
  const [errorText, setErrorText] = useState('');

  const handler = useCallback(
    (error: AdminApiError) =>
      new Promise<boolean>((resolve) => {
        setPassword('');
        setCode('');
        setErrorText('');
        eventBus.emit('sudo:required', { error });
        const next = { error, resolve };
        pendingRef.current = next;
        setPending(next);
      }),
    [],
  );

  useEffect(() => registerSudoApprovalHandler(handler), [handler]);

  useEffect(
    () => () => {
      pendingRef.current?.resolve(false);
      pendingRef.current = null;
    },
    [],
  );

  const mfa = useQuery({
    queryKey: MFA_STATUS_QUERY_KEY,
    queryFn: getMfaStatus,
    enabled: pending !== null,
    staleTime: 0,
  });

  const finish = useCallback(
    (approved: boolean) => {
      const current = pendingRef.current;
      pendingRef.current = null;
      current?.resolve(approved);
      setPending(null);
      setPassword('');
      setCode('');
      setErrorText('');
      setSubmitting(false);
    },
    [],
  );

  const handleCancel = () => {
    if (!submitting) {
      finish(false);
    }
  };

  const handleSubmit = async () => {
    if (password === '') {
      setErrorText(t('sudo.passwordRequired'));
      return;
    }
    setSubmitting(true);
    setErrorText('');
    try {
      const trimmedCode = code.trim();
      await verifySudo(trimmedCode === '' ? { password } : { password, code: trimmedCode });
      Toast.success(t('sudo.success'));
      finish(true);
    } catch (error) {
      setErrorText(adminErrorMessage(error, t('sudo.failed')));
      setSubmitting(false);
    }
  };

  const showSecondFactor = mfa.data?.enabled === true;

  return (
    <Modal
      visible={pending !== null}
      title={t('sudo.title')}
      width={420}
      zIndex={1200}
      footer={null}
      onCancel={handleCancel}
      closeOnEsc={!submitting}
      maskClosable={false}
    >
      <div className="flex flex-col gap-4">
        <Typography.Text type="tertiary">{t('sudo.description')}</Typography.Text>
        {pending !== null && mfa.isPending ? (
          <div className="flex justify-center py-4">
            <Spin />
          </div>
        ) : (
          <>
            <div>
              <Typography.Text strong size="small">
                {t('sudo.password')}
              </Typography.Text>
              <Input
                type="password"
                value={password}
                autoComplete="current-password"
                placeholder={t('sudo.passwordPlaceholder')}
                onChange={(value) => setPassword(value)}
                onEnterPress={() => void handleSubmit()}
                disabled={submitting}
              />
            </div>
            {showSecondFactor ? (
              <div>
                <Typography.Text strong size="small">
                  {t('sudo.code')}
                </Typography.Text>
                <Input
                  value={code}
                  autoComplete="one-time-code"
                  placeholder={t('sudo.codePlaceholder')}
                  onChange={(value) => setCode(value)}
                  onEnterPress={() => void handleSubmit()}
                  disabled={submitting}
                />
                <Typography.Text type="tertiary" size="small">
                  {t('sudo.codeHint')}
                </Typography.Text>
              </div>
            ) : null}
            {errorText !== '' ? <Typography.Text type="danger">{errorText}</Typography.Text> : null}
            <div className="flex justify-end gap-2">
              <Button onClick={handleCancel} disabled={submitting}>
                {t('sudo.cancel')}
              </Button>
              <Button
                type="primary"
                theme="solid"
                loading={submitting}
                onClick={() => void handleSubmit()}
              >
                {t('sudo.submit')}
              </Button>
            </div>
          </>
        )}
      </div>
    </Modal>
  );
}
