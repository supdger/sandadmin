import { useRef, useState } from 'react';
// SAND-DEV-BEGIN
import { useEffect } from 'react';
// SAND-DEV-END

import { Button, Card, Form, Modal, Typography } from '@douyinfe/semi-ui';
import { useQueryClient } from '@tanstack/react-query';
// SAND-DEV-BEGIN
import { useQuery } from '@tanstack/react-query';
// SAND-DEV-END
import { useTranslation } from 'react-i18next';
import { useNavigate, useSearchParams } from 'react-router';

import { login } from '@/api/auth';
// SAND-DEV-BEGIN
import { devLogin, getDevLoginAvailable } from '@/api/auth';
import type { DevLoginAvailability } from '@/api/auth';
// SAND-DEV-END
import { ME_QUERY_KEY } from '@/hooks/useMe';
import { AdminApiError } from '@/lib/adminClient';
import { PATH_FORCE_CHANGE_PASSWORD, PATH_HOME, PATH_INSTALL } from '@/routes/paths';
import { ClickCaptcha } from './ClickCaptcha';

interface LoginFormValues {
  username: string;
  password: string;
}

const CAPTCHA_ERROR_CODES = new Set([
  'CAPTCHA_REQUIRED',
  'CAPTCHA_INVALID',
  'CAPTCHA_EXPIRED',
  'LOGIN_CAPTCHA_REQUIRED',
]);

function readableError(error: unknown, fallback: string): string {
  return error instanceof Error && error.message ? error.message : fallback;
}

function needsCaptcha(error: unknown): boolean {
  return error instanceof AdminApiError && CAPTCHA_ERROR_CODES.has(error.code);
}

function redirectAfterLogin(result: {
  first_setup?: boolean;
  must_change_password?: boolean;
  user?: { must_change_password?: boolean };
}, fallback: string): string {
  if (result.first_setup === true) {
    return PATH_INSTALL;
  }
  if (result.must_change_password === true || result.user?.must_change_password === true) {
    return PATH_FORCE_CHANGE_PASSWORD;
  }
  return fallback;
}

/** 登录页：账号密码永远是主入口；开发免登录只是开发环境底下的辅助入口。 */
export function LoginPage() {
  const { t } = useTranslation('auth');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const [params] = useSearchParams();
  const redirectTarget = params.get('redirect') ?? PATH_HOME;
  // SAND-DEV-BEGIN
  const autoDev = params.get('dev') === '1';
  const autoDevTried = useRef(false);
  // SAND-DEV-END

  const [submitting, setSubmitting] = useState(false);
  const submitInFlight = useRef(false);
  let devSubmitting = false;
  // SAND-DEV-BEGIN
  const [devSubmittingValue, setDevSubmitting] = useState(false);
  devSubmitting = devSubmittingValue;
  // SAND-DEV-END
  const [error, setError] = useState<unknown>(null);
  const [lastValues, setLastValues] = useState<LoginFormValues | null>(null);
  const [captchaRequired, setCaptchaRequired] = useState(true);
  const [loginTicket, setLoginTicket] = useState<string | null>(null);
  const [captchaEpoch, setCaptchaEpoch] = useState(1);

  // SAND-DEV-BEGIN
  const devQuery = useQuery({
    queryKey: ['auth', 'dev-entry', 'available'],
    queryFn: async () => {
      if (!import.meta.env.DEV) {
        return { available: false };
      }
      return getDevLoginAvailable();
    },
    enabled: import.meta.env.DEV,
    retry: false,
    staleTime: 60_000,
  });
  const dev: DevLoginAvailability | null = devQuery.data ?? null;
  const devMode = import.meta.env.DEV && dev?.available === true;
  // SAND-DEV-END

  const finishLogin = (target: string) => {
    queryClient.removeQueries({ queryKey: ME_QUERY_KEY });
    navigate(target, { replace: true });
  };

  const submitLogin = async (values: LoginFormValues) => {
    if (submitInFlight.current) {
      return;
    }
    submitInFlight.current = true;
    setSubmitting(true);
    setError(null);
    setLastValues(values);
    try {
      const result = await login({
        username: values.username.trim(),
        password: values.password,
        loginTicket: loginTicket ?? undefined,
      });
      finishLogin(redirectAfterLogin(result, redirectTarget));
    } catch (e) {
      setLoginTicket(null);
      setCaptchaEpoch((n) => n + 1);
      if (needsCaptcha(e)) {
        setCaptchaRequired(true);
      }
      setError(e);
    } finally {
      submitInFlight.current = false;
      setSubmitting(false);
    }
  };

  // SAND-DEV-BEGIN
  const enterDev = async () => {
    if (submitInFlight.current) {
      return;
    }
    submitInFlight.current = true;
    setDevSubmitting(true);
    setError(null);
    try {
      if (!import.meta.env.DEV) {
        return;
      }
      await devLogin();
      finishLogin(redirectTarget);
    } catch (e) {
      setError(e);
    } finally {
      submitInFlight.current = false;
      setDevSubmitting(false);
    }
  };

  useEffect(() => {
    if (autoDev && devMode && !autoDevTried.current) {
      autoDevTried.current = true;
      void enterDev();
    }
    // enterDev 每次渲染都会换新引用；自动进入只需凭 devMode 触发一次。
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [autoDev, devMode]);
  // SAND-DEV-END

  return (
    <div className="flex min-h-screen items-center justify-center bg-[var(--semi-color-fill-0)] px-4">
      <Card className="w-full" style={{ maxWidth: 420 }}>
        <div className="mb-6">
          <Typography.Title heading={3} style={{ marginBottom: 8 }}>
            {t('login.title')}
          </Typography.Title>
          <Typography.Text type="secondary">{t('login.subtitle')}</Typography.Text>
        </div>

        <Form<LoginFormValues>
          onSubmit={(values) => void submitLogin(values)}
          layout="vertical"
        >
          <Form.Input
            field="username"
            label={t('login.username')}
            placeholder={t('login.usernamePlaceholder')}
            autoComplete="username"
            disabled={submitting || devSubmitting}
            rules={[{ required: true, message: t('login.usernamePlaceholder') }]}
          />
          <Form.Input
            field="password"
            type="password"
            label={t('login.password')}
            placeholder={t('login.passwordPlaceholder')}
            autoComplete="current-password"
            disabled={submitting || devSubmitting}
            rules={[{ required: true, message: t('login.passwordPlaceholder') }]}
          />

          {captchaRequired ? (
            <div className="mb-4">
              <ClickCaptcha
                key={captchaEpoch}
                onVerified={(ticket) => {
                  setLoginTicket(ticket);
                }}
              />
            </div>
          ) : null}

          {error ? (
            <div className="mb-4 rounded-sm border border-[var(--semi-color-danger-light-default)] bg-[var(--semi-color-danger-light-default)] px-3 py-2">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <Typography.Text type="danger">
                  {readableError(error, t('common:errors.system.message'))}
                </Typography.Text>
                {lastValues ? (
                  <Button
                    size="small"
                    disabled={submitting || devSubmitting}
                    onClick={() => void submitLogin(lastValues)}
                  >
                    {t('common:actions.retry')}
                  </Button>
                ) : null}
              </div>
            </div>
          ) : null}

          <Button
            htmlType="submit"
            type="primary"
            theme="solid"
            block
            size="large"
            loading={submitting}
            disabled={devSubmitting}
          >
            {submitting ? t('login.submitting') : t('login.submit')}
          </Button>
        </Form>

        <div className="mt-3 flex justify-end">
          <Button
            type="tertiary"
            theme="borderless"
            size="small"
            onClick={() =>
              Modal.info({
                title: t('login.forgotTitle'),
                content: t('login.forgotContent'),
              })
            }
          >
            {t('login.forgot')}
          </Button>
        </div>

        {/* SAND-DEV-BEGIN */}
        {devMode ? (
          <div className="mt-6 border-t border-[var(--semi-color-border)] pt-4">
            <Typography.Text type="warning" size="small">
              {t('login.devBanner')}
            </Typography.Text>
            <Button
              className="mt-3"
              block
              loading={devSubmitting}
              disabled={submitting}
              onClick={() => void enterDev()}
            >
              {devSubmitting ? t('login.devEntering') : t('login.devEnter')}
            </Button>
          </div>
        ) : null}
        {/* SAND-DEV-END */}
      </Card>
    </div>
  );
}

export default LoginPage;
