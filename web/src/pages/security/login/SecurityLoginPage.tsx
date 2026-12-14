import { useRef, useState } from 'react';

import { Banner, Button, Card, Form, Typography } from '@douyinfe/semi-ui';
import { IconSemiLogo } from '@douyinfe/semi-icons';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form';
import { useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useLocation, useNavigate, useSearchParams } from 'react-router';
import { z } from 'zod';

import { securityLogin } from './securityLoginApi';
import { env } from '@/config/env';
import { apiErrorMessage, ApiError } from '@/lib/apiClient';
import { AuthTopBar } from '@/pages/auth/AuthTopBar';
import { ClickCaptcha } from '@/pages/auth/ClickCaptcha';
import { LoginLeftView } from '@/pages/auth/LoginLeftView';
import { PATH_SECURITY_RECOVERY } from '@/routes/paths';

/** mock/API 用来要求重试前补验证码的业务码。 */
const CODE_NEED_CAPTCHA = 4001;


interface VerifiedCaptcha {
  captchaId: string;
  points: number[];
}

export default function SecurityLoginPage() {
  const { t } = useTranslation('auth');
  const { t: ts } = useTranslation('security');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const location = useLocation();
  const [searchParams] = useSearchParams();
  const formApi = useRef<FormApi<Record<string, unknown>> | null>(null);

  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [needCaptcha, setNeedCaptcha] = useState(false);
  const [captchaEpoch, setCaptchaEpoch] = useState(0);
  const [verified, setVerified] = useState<VerifiedCaptcha | null>(null);
  const [mfaTicket, setMfaTicket] = useState('');
  const [secondFactorCode, setSecondFactorCode] = useState('');

  const stateRedirect = (location.state as { redirect?: string } | null)?.redirect;
  const redirectTo = stateRedirect ?? searchParams.get('redirect') ?? '/';


  const schema = z.object({
    username: z.string().trim().min(1, t('login.usernamePlaceholder')),
    password: z.string().min(1, t('login.passwordPlaceholder')),
  });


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
      const res = await securityLogin({
        username: parsed.data.username,
        password: parsed.data.password,
        ...(verified
          ? { captchaId: verified.captchaId, captchaAnswer: verified.points }
          : {}),
        ...(mfaTicket !== '' ? { mfa_ticket: mfaTicket } : {}),
        ...(secondFactorCode.trim() !== '' ? { second_factor_code: secondFactorCode.trim() } : {}),
      }, queryClient);
      if (res.mfa_required === true && typeof res.mfa_ticket === 'string' && res.mfa_ticket !== '') {
        setMfaTicket(res.mfa_ticket);
        setSecondFactorCode('');
        setError(null);
        return;
      }
      if (res.must_change_password) {
        navigate('/force-change-password', { replace: true });
      } else {
        navigate(redirectTo, { replace: true });
      }
    } catch (e) {
      const message = apiErrorMessage(e, t('login.captchaFailed'));
      setError(message);
      const captchaNeeded = e instanceof ApiError && e.code === CODE_NEED_CAPTCHA;
      if (captchaNeeded) {
        setNeedCaptcha(true);
      }
      if (needCaptcha) {
        // 已消耗的验证码不能复用，重新拉一张。
        setVerified(null);
        setCaptchaEpoch((n) => n + 1);
      }
    } finally {
      setSubmitting(false);
    }
  };


  const showForgot = () => {
    navigate(PATH_SECURITY_RECOVERY);
  };


  const captchaVisible = needCaptcha;

  return (
    <div
      className="flex min-h-screen flex-col"
      style={{ background: 'var(--semi-color-bg-0)' }}
    >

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
                {env.appName}
              </Typography.Title>
              <Typography.Text type="secondary" size="small">
                {t('login.subtitle')}
              </Typography.Text>
            </div>

            {error ? (
              <Banner
                type="danger"
                fullMode={false}
                description={error}
                style={{ marginBottom: 12 }}
                closeIcon={null}
              />
            ) : null}

            <Form
              onSubmit={(values) => {
                void handleSubmit(values as Record<string, unknown>);
              }}
              getFormApi={(api) => {
                formApi.current = api as FormApi<Record<string, unknown>>;
              }}
            >
              <Form.Input
                field="username"
                label={t('login.username')}
                placeholder={t('login.usernamePlaceholder')}
                rules={[{ required: true, message: t('login.usernamePlaceholder') }]}
              />
              <Form.Input
                field="password"
                type="password"
                label={t('login.password')}
                placeholder={t('login.passwordPlaceholder')}
                rules={[{ required: true, message: t('login.passwordPlaceholder') }]}
              />

              {mfaTicket !== '' ? (
                <div className="pb-2">
                  <Banner
                    type="info"
                    fullMode={false}
                    description={ts('loginMfa.challengeHint')}
                    style={{ marginBottom: 12 }}
                    closeIcon={null}
                  />
                  <Form.Input
                    field="secondFactorCode"
                    label={ts('loginMfa.code')}
                    placeholder={ts('loginMfa.codePlaceholder')}
                    rules={[{ required: true, message: ts('loginMfa.codeRequired') }]}
                    onChange={(value) => setSecondFactorCode(value)}
                  />
                </div>
              ) : null}

              {captchaVisible ? (
                <div className="pb-2">
                  <ClickCaptcha
                    key={captchaEpoch}
                    onVerified={(captchaId, points) => setVerified({ captchaId, points })}
                  />
                </div>
              ) : null}

              <Button
                htmlType="submit"
                type="primary"
                theme="solid"
                block
                loading={submitting}
              >
                {submitting ? t('login.submitting') : t('login.submit')}
              </Button>
              <div className="flex justify-end pt-3">
                <Button theme="borderless" size="small" onClick={showForgot}>
                  {t('login.forgot')}
                </Button>
              </div>
            </Form>
          </Card>
        </div>
      </div>
    </div>
  );
}
