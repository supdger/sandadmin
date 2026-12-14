import { useEffect, useMemo, useRef, useState } from 'react';

import { Banner, Button, Card, Form, Typography } from '@douyinfe/semi-ui';
import { IconSemiLogo, IconTickCircle } from '@douyinfe/semi-icons';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { z } from 'zod';

import { resetRecoveryPassword, verifyRecoveryToken } from '@/api/v1/recovery';
import { Loading } from '@/components/Loading';
import { env } from '@/config/env';
import { isAdminApiError } from '@/lib/adminClient';
import { PATH_LOGIN, PATH_SECURITY_RECOVERY } from '@/routes/paths';
import { PasswordStrengthMeter } from '../components/PasswordStrengthMeter';
import { AuthTopBar } from '@/pages/auth/AuthTopBar';
import { LoginLeftView } from '@/pages/auth/LoginLeftView';
import { clearRecoveryHash, readRecoveryToken } from './recoveryToken';

type PageState = 'checking' | 'invalid' | 'ready' | 'success';

export default function RecoveryResetPage() {
  const { t } = useTranslation('security');
  const navigate = useNavigate();
  const formApi = useRef<FormApi<Record<string, unknown>> | null>(null);
  const [token, setToken] = useState(() => readRecoveryToken(window.location.hash));
  const [state, setState] = useState<PageState>(token === '' ? 'invalid' : 'checking');
  const [error, setError] = useState<string | null>(token === '' ? t('recovery.invalidLink') : null);
  const [submitting, setSubmitting] = useState(false);
  const [newPassword, setNewPassword] = useState('');

  useEffect(() => {
    clearRecoveryHash();
    if (token === '') {
      return;
    }
    let cancelled = false;
    verifyRecoveryToken(token)
      .then(() => {
        if (!cancelled) {
          setState('ready');
          setError(null);
        }
      })
      .catch((e) => {
        if (!cancelled) {
          setState('invalid');
          setError(isAdminApiError(e) ? e.message : t('recovery.invalidLink'));
        }
      });
    return () => {
      cancelled = true;
    };
  }, [token, t]);

  const schema = useMemo(
    () =>
      z
        .object({
          newPassword: z
            .string()
            .min(8, t('recovery.passwordMin'))
            .max(128, t('recovery.passwordMax'))
            .refine((v) => /[A-Za-z]/.test(v) && /\d/.test(v), t('recovery.passwordMixed')),
          confirmPassword: z.string().min(1, t('forceChange.required')),
        })
        .refine((d) => d.newPassword === d.confirmPassword, {
          path: ['confirmPassword'],
          message: t('forceChange.mismatch'),
        }),
    [t],
  );

  const handleSubmit = async (values: Record<string, unknown>) => {
    const parsed = schema.safeParse(values);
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
      await resetRecoveryPassword(token, parsed.data.newPassword);
      setToken('');
      setState('success');
    } catch (e) {
      if (isAdminApiError(e)) {
        setError(e.message);
        const serverField = e.fields?.new_password?.[0];
        if (serverField) {
          formApi.current?.setError('newPassword', serverField);
        }
      } else {
        setError(t('common:errors.system.message'));
      }
    } finally {
      setSubmitting(false);
    }
  };

  if (state === 'checking') {
    return <Loading fullPage />;
  }

  return (
    <div className="flex min-h-screen flex-col" style={{ background: 'var(--semi-color-bg-0)' }}>
      <AuthTopBar />
      <div className="flex flex-1">
        <LoginLeftView className="hidden lg:flex" />
        <div className="flex flex-1 items-center justify-center">
          <Card style={{ width: 420 }} shadows="hover">
            <div className="flex flex-col items-center gap-2 pb-4">
              {env.appLogo ? (
                <img src={env.appLogo} alt={env.appName} style={{ height: 44 }} />
              ) : (
                <IconSemiLogo size="extra-large" style={{ color: 'var(--semi-color-primary)' }} />
              )}
              <Typography.Title heading={4} style={{ margin: 0 }}>
                {state === 'success' ? t('recovery.successTitle') : t('recovery.resetTitle')}
              </Typography.Title>
              <Typography.Text type="secondary" size="small">
                {state === 'success' ? t('recovery.successDescription') : t('recovery.resetDescription')}
              </Typography.Text>
            </div>

            {error ? (
              <Banner type="danger" fullMode={false} description={error} style={{ marginBottom: 12 }} closeIcon={null} />
            ) : null}

            {state === 'ready' ? (
              <>
                <div className="pb-4">
                  <Typography.Text strong size="small">
                    {t('recovery.policyTitle')}
                  </Typography.Text>
                  <ul className="m-0 flex flex-col gap-1 pt-2" style={{ listStyle: 'none', padding: 0 }}>
                    {[t('recovery.passwordMin'), t('recovery.passwordMixed')].map((rule) => (
                      <li key={rule} className="flex items-center gap-1">
                        <IconTickCircle style={{ color: 'var(--semi-color-success)' }} />
                        <Typography.Text size="small">{rule}</Typography.Text>
                      </li>
                    ))}
                  </ul>
                </div>
                <Form
                  onSubmit={(values) => void handleSubmit(values as Record<string, unknown>)}
                  getFormApi={(api) => {
                    formApi.current = api as FormApi<Record<string, unknown>>;
                  }}
                >
                  <Form.Input
                    field="newPassword"
                    type="password"
                    label={t('forceChange.newPassword')}
                    placeholder={t('forceChange.newPasswordPlaceholder')}
                    rules={[{ required: true, message: t('forceChange.required') }]}
                    onChange={(value) => setNewPassword(value)}
                  />
                  <div className="-mt-3 pb-3">
                    <PasswordStrengthMeter password={newPassword} />
                  </div>
                  <Form.Input
                    field="confirmPassword"
                    type="password"
                    label={t('forceChange.confirmPassword')}
                    placeholder={t('forceChange.confirmPasswordPlaceholder')}
                    rules={[{ required: true, message: t('forceChange.required') }]}
                  />
                  <Button htmlType="submit" type="primary" theme="solid" block loading={submitting}>
                    {t('recovery.resetSubmit')}
                  </Button>
                </Form>
              </>
            ) : null}

            {state === 'success' ? (
              <Button type="primary" theme="solid" block onClick={() => navigate(PATH_LOGIN, { replace: true })}>
                {t('recovery.goLogin')}
              </Button>
            ) : null}
            {state === 'invalid' ? (
              <div className="flex flex-col gap-2">
                <Button type="primary" theme="solid" block onClick={() => navigate(PATH_SECURITY_RECOVERY)}>
                  {t('recovery.applyAgain')}
                </Button>
                <Button theme="borderless" size="small" onClick={() => navigate(PATH_LOGIN)}>
                  {t('recovery.backLogin')}
                </Button>
              </div>
            ) : null}
          </Card>
        </div>
      </div>
    </div>
  );
}
