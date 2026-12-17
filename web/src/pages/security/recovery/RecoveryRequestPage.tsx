import { useMemo, useRef, useState } from 'react';

import { Banner, Button, Card, Form, Radio, Typography } from '@douyinfe/semi-ui';
import { IconSemiLogo, IconTickCircle } from '@douyinfe/semi-icons';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { z } from 'zod';

import {
  getRecoveryCapability,
  requestRecoveryEmail,
  requestRecoverySms,
  resetRecoveryPassword,
  verifyRecoverySms,
} from '@/api/v1/recovery';
import { env } from '@/config/env';
import { isAdminApiError } from '@/lib/adminClient';
import { PATH_LOGIN } from '@/routes/paths';
import { PasswordStrengthMeter } from '../components/PasswordStrengthMeter';
import { AuthTopBar } from '@/pages/auth/AuthTopBar';
import { LoginLeftView } from '@/pages/auth/LoginLeftView';

type RecoveryChannel = 'sms' | 'email';
type RecoveryStep = 'request' | 'code' | 'password' | 'success';

export default function RecoveryRequestPage() {
  const { t } = useTranslation('security');
  const navigate = useNavigate();
  const formApi = useRef<FormApi<Record<string, unknown>> | null>(null);
  const capabilityQuery = useQuery({ queryKey: ['recoveryCapability'], queryFn: getRecoveryCapability, retry: false });
  const [channel, setChannel] = useState<RecoveryChannel | ''>('');
  const [step, setStep] = useState<RecoveryStep>('request');
  const [account, setAccount] = useState('');
  const [ticket, setTicket] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [doneMessage, setDoneMessage] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [newPassword, setNewPassword] = useState('');

  const channels = useMemo(
    () => (capabilityQuery.data?.channels ?? []).filter((item): item is RecoveryChannel => item === 'sms' || item === 'email'),
    [capabilityQuery.data?.channels],
  );

  const activeChannel: RecoveryChannel | '' = channel !== '' && channels.includes(channel) ? channel : channels.at(0) ?? '';

  const accountSchema = z.object({
    account: z.string().trim().min(1, t('recovery.accountRequired')),
  });

  const codeSchema = z.object({
    code: z.string().trim().regex(/^[0-9]{6}$/, t('recovery.codeRequired')),
  });

  const passwordSchema = z
    .object({
      newPassword: z
        .string()
        .min(8, t('recovery.passwordMin'))
        .max(128, t('recovery.passwordMax'))
        .refine((value) => /[A-Za-z]/.test(value) && /\d/.test(value), t('recovery.passwordMixed')),
      confirmPassword: z.string().min(1, t('recovery.confirmRequired')),
    })
    .refine((data) => data.newPassword === data.confirmPassword, {
      path: ['confirmPassword'],
      message: t('recovery.passwordMismatch'),
    });

  const resetForChannel = (next: RecoveryChannel) => {
    setChannel(next);
    setStep('request');
    setTicket('');
    setError(null);
    setDoneMessage(null);
  };

  const handleSubmit = async (values: Record<string, unknown>) => {
    const parsed = accountSchema.safeParse(values);
    if (!parsed.success || activeChannel === '') {
      formApi.current?.setError('account', parsed.error?.issues[0]?.message ?? t('recovery.accountRequired'));
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const result = activeChannel === 'sms'
        ? await requestRecoverySms(parsed.data.account)
        : await requestRecoveryEmail(parsed.data.account);
      setAccount(parsed.data.account);
      setDoneMessage(result.message);
      if (activeChannel === 'sms') {
        setStep('code');
      }
    } catch (e) {
      setError(isAdminApiError(e) ? e.message : t('common:errors.system.message'));
    } finally {
      setSubmitting(false);
    }
  };

  const handleCode = async (values: Record<string, unknown>) => {
    const parsed = codeSchema.safeParse(values);
    if (!parsed.success) {
      formApi.current?.setError('code', parsed.error.issues[0]?.message ?? t('recovery.codeRequired'));
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      const result = await verifyRecoverySms(account, parsed.data.code);
      setTicket(result.ticket);
      setDoneMessage(null);
      setStep('password');
    } catch (e) {
      setError(isAdminApiError(e) ? e.message : t('common:errors.system.message'));
    } finally {
      setSubmitting(false);
    }
  };

  const handlePassword = async (values: Record<string, unknown>) => {
    const parsed = passwordSchema.safeParse(values);
    if (!parsed.success) {
      const shown = new Set<string>();
      for (const issue of parsed.error.issues) {
        const field = String(issue.path[0]);
        if (!shown.has(field)) {
          shown.add(field);
          formApi.current?.setError(field, issue.message);
        }
      }
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      await resetRecoveryPassword(ticket, parsed.data.newPassword);
      setTicket('');
      setStep('success');
    } catch (e) {
      setError(isAdminApiError(e) ? e.message : t('common:errors.system.message'));
      if (isAdminApiError(e) && e.fields?.new_password?.[0]) {
        formApi.current?.setError('newPassword', e.fields.new_password[0]);
      }
    } finally {
      setSubmitting(false);
    }
  };

  const passwordRules = [t('recovery.passwordMin'), t('recovery.passwordMax'), t('recovery.passwordMixed')];

  return (
    <div className="flex min-h-screen flex-col" style={{ background: 'var(--semi-color-bg-0)' }}>
      <AuthTopBar />
      <div className="flex flex-1">
        <LoginLeftView className="hidden lg:flex" />
        <div className="flex flex-1 items-center justify-center">
          <Card style={{ width: 400 }} shadows="hover">
            <div className="flex flex-col items-center gap-2 pb-4">
              {env.appLogo ? (
                <img src={env.appLogo} alt={env.appName} style={{ height: 44 }} />
              ) : (
                <IconSemiLogo size="extra-large" style={{ color: 'var(--semi-color-primary)' }} />
              )}
              <Typography.Title heading={4} style={{ margin: 0 }}>
                {step === 'password' || step === 'success' ? t('recovery.resetTitle') : t('recovery.requestTitle')}
              </Typography.Title>
              <Typography.Text type="secondary" size="small">
                {step === 'password' || step === 'success' ? t('recovery.resetDescription') : t('recovery.requestDescription')}
              </Typography.Text>
            </div>

            {error ? (
              <Banner type="danger" fullMode={false} description={error} style={{ marginBottom: 12 }} closeIcon={null} />
            ) : null}
            {doneMessage ? (
              <Banner type="success" fullMode={false} description={doneMessage} style={{ marginBottom: 12 }} closeIcon={null} />
            ) : null}

            {step === 'request' && channels.length > 1 ? (
              <div className="flex justify-center pb-4">
                <Radio.Group type="button" value={activeChannel} onChange={(e) => resetForChannel(e.target.value as RecoveryChannel)}>
                  {channels.includes('sms') ? <Radio value="sms">{t('recovery.channelSms')}</Radio> : null}
                  {channels.includes('email') ? <Radio value="email">{t('recovery.channelEmail')}</Radio> : null}
                </Radio.Group>
              </div>
            ) : null}

            {step === 'request' && doneMessage === null && activeChannel !== '' ? (
              <Form
                key={`request-${activeChannel}`}
                onSubmit={(values) => void handleSubmit(values as Record<string, unknown>)}
                getFormApi={(api) => {
                  formApi.current = api as FormApi<Record<string, unknown>>;
                }}
              >
                <Form.Input
                  field="account"
                  label={t('recovery.account')}
                  placeholder={t('recovery.accountPlaceholder')}
                  rules={[{ required: true, message: t('recovery.accountRequired') }]}
                />
                <Button htmlType="submit" type="primary" theme="solid" block loading={submitting}>
                  {submitting ? t('recovery.sending') : activeChannel === 'sms' ? t('recovery.sendSms') : t('recovery.send')}
                </Button>
              </Form>
            ) : null}

            {step === 'code' ? (
              <Form
                key="sms-code"
                onSubmit={(values) => void handleCode(values as Record<string, unknown>)}
                getFormApi={(api) => {
                  formApi.current = api as FormApi<Record<string, unknown>>;
                }}
              >
                <Form.Input
                  field="code"
                  label={t('recovery.code')}
                  placeholder={t('recovery.codePlaceholder')}
                  rules={[{ required: true, message: t('recovery.codeRequired') }]}
                />
                <Button htmlType="submit" type="primary" theme="solid" block loading={submitting}>
                  {submitting ? t('recovery.verifying') : t('recovery.verifyCode')}
                </Button>
              </Form>
            ) : null}

            {step === 'password' ? (
              <>
                <div className="pb-4">
                  <Typography.Text strong size="small">
                    {t('recovery.policyTitle')}
                  </Typography.Text>
                  <ul className="m-0 flex flex-col gap-1 pt-2" style={{ listStyle: 'none', padding: 0 }}>
                    {passwordRules.map((rule) => (
                      <li key={rule} className="flex items-center gap-1">
                        <IconTickCircle style={{ color: 'var(--semi-color-success)' }} />
                        <Typography.Text size="small">{rule}</Typography.Text>
                      </li>
                    ))}
                  </ul>
                </div>
                <Form
                  key="sms-password"
                  onSubmit={(values) => void handlePassword(values as Record<string, unknown>)}
                  getFormApi={(api) => {
                    formApi.current = api as FormApi<Record<string, unknown>>;
                  }}
                >
                  <Form.Input
                    field="newPassword"
                    type="password"
                    label={t('recovery.newPassword')}
                    placeholder={t('recovery.newPasswordPlaceholder')}
                    rules={[{ required: true, message: t('recovery.passwordRequired') }]}
                    onChange={(value) => setNewPassword(value)}
                  />
                  <div className="-mt-3 pb-3">
                    <PasswordStrengthMeter password={newPassword} />
                  </div>
                  <Form.Input
                    field="confirmPassword"
                    type="password"
                    label={t('recovery.confirmPassword')}
                    placeholder={t('recovery.confirmPasswordPlaceholder')}
                    rules={[{ required: true, message: t('recovery.confirmRequired') }]}
                  />
                  <Button htmlType="submit" type="primary" theme="solid" block loading={submitting}>
                    {t('recovery.resetSubmit')}
                  </Button>
                </Form>
              </>
            ) : null}

            {step === 'success' ? (
              <Banner
                type="success"
                fullMode={false}
                title={t('recovery.successTitle')}
                description={t('recovery.successDescription')}
                style={{ marginBottom: 12 }}
                closeIcon={null}
              />
            ) : null}

            <div className="flex justify-center pt-3">
              <Button theme="borderless" size="small" onClick={() => navigate(PATH_LOGIN)}>
                {step === 'success' ? t('recovery.goLogin') : t('recovery.backLogin')}
              </Button>
            </div>
          </Card>
        </div>
      </div>
    </div>
  );
}
