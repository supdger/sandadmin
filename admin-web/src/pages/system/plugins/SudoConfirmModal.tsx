import { useEffect, useState } from 'react';

import { Input, Modal, Radio, RadioGroup, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import {
  createSudoChallenge,
  requestHashOf,
  verifySudoChallenge,
  type SudoChallengeResponse,
  type SudoOperation,
} from '@/api/v1/plugins';
import { adminErrorMessage } from '@/lib/adminError';

export interface SudoChallengeTarget {
  operation: SudoOperation;
  pluginCode: string;
  pluginName: string;
  actionLabel: string;
  targetVersion?: string | null;
  packageSha256?: string | null;
  requestBody: unknown;
}

export interface SudoConfirmModalProps {
  visible: boolean;
  target: SudoChallengeTarget | null;
  onCancel: () => void;
  onVerified: (sudoToken: string) => void;
}

/** 插件管理页自己的二次确认弹层；口令只提交给契约端点，不落地保存。 */
export function SudoConfirmModal({ visible, target, onCancel, onVerified }: SudoConfirmModalProps) {
  const { t } = useTranslation('plugins');
  const [challenge, setChallenge] = useState<SudoChallengeResponse | null>(null);
  const [method, setMethod] = useState<'password' | 'totp'>('password');
  const [credential, setCredential] = useState('');
  const [preparing, setPreparing] = useState(true);
  const [submitting, setSubmitting] = useState(false);
  const [errorText, setErrorText] = useState<string | null>(null);

  useEffect(() => {
    if (!visible || !target) return;
    let cancelled = false;
    void (async () => {
      try {
        const requestHash = await requestHashOf(target.requestBody);
        const next = await createSudoChallenge({
          operation: target.operation,
          plugin_code: target.pluginCode,
          target_version: target.targetVersion ?? null,
          package_sha256: target.packageSha256 ?? null,
          request_hash: requestHash,
        });
        if (cancelled) return;
        setChallenge(next);
        setMethod(next.methods[0] ?? 'password');
      } catch (error) {
        if (cancelled) return;
        setErrorText(adminErrorMessage(error, t('sudo.unavailable')));
      } finally {
        if (!cancelled) setPreparing(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [visible, target, t]);

  const close = () => {
    setCredential('');
    setErrorText(null);
    onCancel();
  };

  const submit = () => {
    const credentialValue = method === 'totp' ? credential.trim() : credential;
    if (!challenge || credentialValue === '') return;
    setSubmitting(true);
    setErrorText(null);
    void (async () => {
      try {
        const approval = await verifySudoChallenge({
          challenge_id: challenge.challenge_id,
          method,
          credential: credentialValue,
        });
        setCredential('');
        onVerified(approval.sudo_token);
      } catch (error) {
        setErrorText(adminErrorMessage(error, t('sudo.failed')));
      } finally {
        setSubmitting(false);
      }
    })();
  };

  return (
    <Modal
      visible={visible}
      title={t('sudo.title')}
      okText={t('sudo.confirm')}
      cancelText={t('sudo.cancel')}
      confirmLoading={submitting}
      okButtonProps={{ disabled: preparing || challenge === null || credential === '' }}
      onCancel={close}
      onOk={submit}
    >
      <div className="flex flex-col gap-3">
        <Typography.Paragraph style={{ margin: 0 }}>
          {t('sudo.description', {
            name: target?.pluginName ?? '',
            action: target?.actionLabel ?? '',
          })}
        </Typography.Paragraph>
        {preparing ? (
          <Typography.Text type="secondary">{t('sudo.preparing')}</Typography.Text>
        ) : null}
        {challenge && challenge.methods.length > 1 ? (
          <div>
            <Typography.Text strong>{t('sudo.method')}</Typography.Text>
            <RadioGroup
              className="mt-2"
              value={method}
              onChange={(event) => {
                setMethod(event.target.value as 'password' | 'totp');
                setCredential('');
              }}
            >
              {challenge.methods.includes('password') ? <Radio value="password">{t('sudo.usePassword')}</Radio> : null}
              {challenge.methods.includes('totp') ? <Radio value="totp">{t('sudo.useTotp')}</Radio> : null}
            </RadioGroup>
          </div>
        ) : null}
        {challenge ? (
          <Input
            autoFocus
            type={method === 'password' ? 'password' : 'text'}
            value={credential}
            onChange={setCredential}
            placeholder={method === 'password' ? t('sudo.password') : t('sudo.totp')}
            onEnterPress={submit}
          />
        ) : null}
        {errorText ? <Typography.Text type="danger">{errorText}</Typography.Text> : null}
      </div>
    </Modal>
  );
}
