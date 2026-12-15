import { useEffect, useRef, useState } from 'react';

import { Button, Input, Modal, Spin, Toast, Typography } from '@douyinfe/semi-ui';
import * as QRCode from 'qrcode';
import { useTranslation } from 'react-i18next';

import {
  confirmMfaEnrollment,
  startMfaEnrollment,
  type MfaEnrollmentStart,
} from '@/api/v1/security';
import { adminErrorMessage } from '@/lib/adminError';

export interface MfaEnrollmentModalProps {
  visible: boolean;
  onClose: () => void;
  onEnabled: () => void;
}

function groupedSecret(secret: string): string {
  return secret.replace(/(.{4})/g, '$1 ').trim();
}

/** 双因素首次绑定弹窗；密钥与恢复码只留在本弹窗状态里，关闭即丢弃。 */
export function MfaEnrollmentModal({ visible, onClose, onEnabled }: MfaEnrollmentModalProps) {
  const { t } = useTranslation('security');
  const [enrollment, setEnrollment] = useState<MfaEnrollmentStart | null>(null);
  const [code, setCode] = useState('');
  const [recoveryCodes, setRecoveryCodes] = useState<string[]>([]);
  const [loading, setLoading] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [errorText, setErrorText] = useState('');
  const canvasRef = useRef<HTMLCanvasElement | null>(null);

  useEffect(() => {
    if (!visible) {
      return;
    }
    let active = true;
    startMfaEnrollment()
      .then((data) => {
        if (active) {
          setEnrollment(data);
        }
      })
      .catch((error) => {
        if (active) {
          setErrorText(adminErrorMessage(error, t('mfa.loadFailed')));
        }
      })
      .finally(() => {
        if (active) {
          setLoading(false);
        }
      });
    return () => {
      active = false;
    };
  }, [visible, t]);


  useEffect(() => {
    const canvas = canvasRef.current;
    if (!enrollment || canvas === null) {
      return;
    }
    let active = true;
    QRCode.toCanvas(canvas, enrollment.otpauth_url, { margin: 1, width: 192 }).catch(() => {
      if (active) {
        setErrorText(t('common:errors.system.message'));
      }
    });
    return () => {
      active = false;
    };
  }, [enrollment, t]);

  const copySecret = async () => {
    if (!enrollment) {
      return;
    }
    try {
      await navigator.clipboard.writeText(enrollment.secret);
      Toast.success(t('mfa.copied'));
    } catch {
      Toast.error(t('common:errors.system.message'));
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

  const handleSubmit = async () => {
    const trimmedCode = code.trim();
    if (trimmedCode === '') {
      setErrorText(t('mfa.codeRequired'));
      return;
    }
    setSubmitting(true);
    setErrorText('');
    try {
      const result = await confirmMfaEnrollment(trimmedCode);
      setRecoveryCodes(result.recovery_codes);
      Toast.success(t('mfa.bindSuccess'));
      onEnabled();
    } catch (error) {
      setErrorText(adminErrorMessage(error, t('common:errors.system.message')));
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <Modal
      visible={visible}
      title={recoveryCodes.length > 0 ? t('mfa.recoveryTitle') : t('mfa.enrollmentTitle')}
      width={480}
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
            <Button type="primary" theme="solid" onClick={onClose}>
              {t('mfa.recoveryDone')}
            </Button>
          </div>
        </div>
      ) : loading ? (
        <div className="flex justify-center py-8">
          <Spin />
        </div>
      ) : (
        <div className="flex flex-col gap-4">
          <Typography.Text type="tertiary">{t('mfa.scanHint')}</Typography.Text>
          {enrollment !== null ? (
            <canvas ref={canvasRef} width={192} height={192} className="rounded border" />
          ) : null}
          {enrollment ? (
            <div className="flex items-center gap-2">
              <Typography.Text strong>{t('mfa.manualKey')}</Typography.Text>
              <Typography.Text copyable={false} className="font-mono">
                {groupedSecret(enrollment.secret)}
              </Typography.Text>
              <Button size="small" onClick={() => void copySecret()}>
                {t('mfa.copy')}
              </Button>
            </div>
          ) : null}
          <div>
            <Typography.Text strong size="small">
              {t('mfa.codeLabel')}
            </Typography.Text>
            <Input
              value={code}
              autoComplete="one-time-code"
              placeholder={t('mfa.codePlaceholder')}
              onChange={(value) => setCode(value)}
              onEnterPress={() => void handleSubmit()}
              disabled={submitting || enrollment === null}
            />
          </div>
          {errorText !== '' ? <Typography.Text type="danger">{errorText}</Typography.Text> : null}
          <div className="flex justify-end gap-2">
            <Button onClick={onClose} disabled={submitting}>
              {t('common:actions.cancel')}
            </Button>
            <Button
              type="primary"
              theme="solid"
              loading={submitting}
              disabled={enrollment === null}
              onClick={() => void handleSubmit()}
            >
              {t('mfa.confirmBind')}
            </Button>
          </div>
        </div>
      )}
    </Modal>
  );
}
