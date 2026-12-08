import { useState } from 'react';

import { Button, Modal, Toast, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import { disableMfa, replaceRecoveryCodes } from '@/api/v1/security';
import { adminErrorMessage } from '@/lib/adminError';

export interface MfaCodeModalProps {
  visible: boolean;
  action: 'regenerate' | 'disable';
  onClose: () => void;
  onDone: () => void;
}

/** 恢复码重置 / 关闭双因素共用的验证码弹窗；新恢复码只在成功后显示一次。 */
export function MfaCodeModal({ visible, action, onClose, onDone }: MfaCodeModalProps) {
  const { t } = useTranslation('security');
  const [submitting, setSubmitting] = useState(false);
  const [errorText, setErrorText] = useState('');
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);

  const handleSubmit = async () => {
    setSubmitting(true);
    setErrorText('');
    try {
      if (action === 'regenerate') {
        const result = await replaceRecoveryCodes();
        setRecoveryCodes(result.recovery_codes);
        Toast.success(t('mfa.regenerateSuccess'));
      } else {
        await disableMfa();
        Toast.success(t('mfa.closeSuccess'));
        onDone();
        onClose();
      }
    } catch (error) {
      setErrorText(adminErrorMessage(error, t('common:errors.system.message')));
    } finally {
      setSubmitting(false);
    }
  };

  const copyRecoveryCodes = async () => {
    try {
      await navigator.clipboard.writeText(recoveryCodes.join('\n'));
      Toast.success(t('mfa.copied'));
    } catch {
      Toast.error(t('common:errors.system.message'));
    }
  };

  const finishRecovery = () => {
    onDone();
    onClose();
  };

  return (
    <Modal
      visible={visible}
      title={
        recoveryCodes.length > 0
          ? t('mfa.recoveryTitle')
          : action === 'regenerate'
            ? t('mfa.regenerateTitle')
            : t('mfa.closeTitle')
      }
      width={460}
      footer={null}
      onCancel={onClose}
      closeOnEsc={!submitting}
      maskClosable={false}
    >
      {recoveryCodes.length > 0 ? (
        <div className="flex flex-col gap-4">
          <Typography.Text type="warning">{t('mfa.recoveryHint')}</Typography.Text>
          <div className="grid grid-cols-2 gap-2 rounded border border-solid border-gray-200 p-3 font-mono text-sm">
            {recoveryCodes.map((recoveryCode) => (
              <span key={recoveryCode}>{recoveryCode}</span>
            ))}
          </div>
          <div className="flex justify-end gap-2">
            <Button onClick={() => void copyRecoveryCodes()}>{t('mfa.copy')}</Button>
            <Button type="primary" theme="solid" onClick={finishRecovery}>
              {t('mfa.recoveryDone')}
            </Button>
          </div>
        </div>
      ) : (
        <div className="flex flex-col gap-4">
          <Typography.Text type="tertiary">
            {action === 'regenerate' ? t('mfa.regenerateHint') : t('mfa.closeHint')}
          </Typography.Text>
          {errorText !== '' ? <Typography.Text type="danger">{errorText}</Typography.Text> : null}
          <div className="flex justify-end gap-2">
            <Button onClick={onClose} disabled={submitting}>
              {t('common:actions.cancel')}
            </Button>
            <Button
              type={action === 'disable' ? 'danger' : 'primary'}
              theme="solid"
              loading={submitting}
              onClick={() => void handleSubmit()}
            >
              {t('mfa.submit')}
            </Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
