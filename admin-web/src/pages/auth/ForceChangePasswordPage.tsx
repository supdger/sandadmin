import { useMemo, useRef, useState } from 'react';

import { Banner, Button, Card, Form, Toast, Typography } from '@douyinfe/semi-ui';
import { IconSemiLogo, IconTickCircle } from '@douyinfe/semi-icons';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Navigate, useNavigate } from 'react-router';
import { z } from 'zod';

import { changePassword, getPasswordRule } from '@/api/v1/profile';
import { ErrorState } from '@/components/ErrorState';
import { Loading } from '@/components/Loading';
import { env } from '@/config/env';
import { ME_QUERY_KEY, useMe } from '@/hooks/useMe';
import { AdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { PATH_HOME, PATH_LOGIN } from '@/routes/paths';

interface PasswordValues {
  old_password: string;
  new_password: string;
  confirm_password: string;
}

export default function ForceChangePasswordPage() {
  const { t } = useTranslation('auth');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const me = useMe();
  const policyQuery = useQuery({
    queryKey: ['passwordPolicy'],
    queryFn: getPasswordRule,
    retry: false,
  });
  const formApi = useRef<FormApi<Record<string, unknown>> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);

  const policy = policyQuery.data;

  const schema = useMemo(() => {
    if (!policy) return null;
    const username = (me.data?.username ?? '').toLowerCase();
    return z
      .object({
        old_password: z.string().min(1, t('forceChange.required')),
        new_password: z
          .string()
          .min(policy.min_length, t('forceChange.rules.minLength', { count: policy.min_length }))
          .refine(
            (v) => !policy.require_letter || /[a-zA-Z]/.test(v),
            t('forceChange.rules.letter'),
          )
          .refine((v) => !policy.require_digit || /\d/.test(v), t('forceChange.rules.digit'))
          .refine(
            (v) => !(policy.forbid_same_as_username && username) || v.toLowerCase() !== username,
            t('forceChange.rules.sameAsUsername'),
          ),
        confirm_password: z.string().min(1, t('forceChange.required')),
      })
      .refine((d) => d.new_password === d.confirm_password, {
        path: ['confirm_password'],
        message: t('forceChange.mismatch'),
      });
  }, [policy, me.data?.username, t]);

  if (me.isPending || policyQuery.isPending) {
    return <Loading fullPage />;
  }

  if (
    me.error instanceof AdminApiError &&
    (me.error.httpStatus === 401 ||
      me.error.code === 'UNAUTHENTICATED' ||
      me.error.code === 'SESSION_EXPIRED')
  ) {
    return <Navigate to={PATH_LOGIN} replace />;
  }

  if (me.isError) {
    return <ErrorState kind="500" error={me.error} showHome={false} onRetry={() => void me.refetch()} />;
  }

  if (policyQuery.isError) {
    return (
      <ErrorState
        kind="500"
        error={policyQuery.error}
        showHome={false}
        onRetry={() => void policyQuery.refetch()}
      />
    );
  }

  if (me.data && !me.data.must_change_password) {
    return <Navigate to={PATH_HOME} replace />;
  }

  const handleSubmit = async (values: PasswordValues) => {
    if (!schema || submitting) return;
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
      await changePassword({
        old_password: parsed.data.old_password,
        new_password: parsed.data.new_password,
      });
      Toast.success(t('forceChange.success'));
      queryClient.removeQueries({ queryKey: ME_QUERY_KEY });
      navigate(PATH_HOME, { replace: true });
    } catch (e) {
      setError(adminErrorMessage(e, t('common:errors.system.message')));
      if (e instanceof AdminApiError && e.fields) {
        for (const [field, messages] of Object.entries(e.fields)) {
          formApi.current?.setError(field, messages[0] ?? '');
        }
      }
    } finally {
      setSubmitting(false);
    }
  };

  const rules: string[] = policy
    ? [
        t('forceChange.rules.minLength', { count: policy.min_length }),
        ...(policy.require_letter ? [t('forceChange.rules.letter')] : []),
        ...(policy.require_digit ? [t('forceChange.rules.digit')] : []),
        ...(policy.forbid_weak ? [t('forceChange.rules.weak')] : []),
        ...(policy.forbid_same_as_username ? [t('forceChange.rules.sameAsUsername')] : []),
        ...(policy.forbid_same_as_previous > 0
          ? [t('forceChange.rules.history', { count: policy.forbid_same_as_previous })]
          : []),
      ]
    : [];

  return (
    <div
      className="flex min-h-screen items-center justify-center"
      style={{ background: 'var(--semi-color-bg-0)' }}
    >
      <Card style={{ width: 440 }} shadows="hover">
        <div className="flex flex-col items-center gap-2 pb-4">
          {env.appLogo ? (
            <img src={env.appLogo} alt={env.appName} style={{ height: 44 }} />
          ) : (
            <IconSemiLogo size="extra-large" style={{ color: 'var(--semi-color-primary)' }} />
          )}
          <Typography.Title heading={4} style={{ margin: 0 }}>
            {t('forceChange.title')}
          </Typography.Title>
          <Typography.Text type="secondary" size="small">
            {t('forceChange.description')}
          </Typography.Text>
        </div>

        {policy ? (
          <div className="pb-4">
            <Typography.Text strong size="small">
              {t('forceChange.policyTitle')}
            </Typography.Text>
            <ul className="m-0 flex flex-col gap-1 pt-2" style={{ listStyle: 'none', padding: 0 }}>
              {rules.map((rule) => (
                <li key={rule} className="flex items-center gap-1">
                  <IconTickCircle style={{ color: 'var(--semi-color-success)' }} />
                  <Typography.Text size="small">{rule}</Typography.Text>
                </li>
              ))}
            </ul>
          </div>
        ) : null}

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
          onSubmit={(values) => void handleSubmit(values as PasswordValues)}
          getFormApi={(api) => {
            formApi.current = api as FormApi<Record<string, unknown>>;
          }}
        >
          <Form.Input
            field="old_password"
            type="password"
            label={t('forceChange.oldPassword')}
            placeholder={t('forceChange.oldPasswordPlaceholder')}
            rules={[{ required: true, message: t('forceChange.required') }]}
          />
          <Form.Input
            field="new_password"
            type="password"
            label={t('forceChange.newPassword')}
            placeholder={t('forceChange.newPasswordPlaceholder')}
            rules={[{ required: true, message: t('forceChange.required') }]}
          />
          <Form.Input
            field="confirm_password"
            type="password"
            label={t('forceChange.confirmPassword')}
            placeholder={t('forceChange.confirmPasswordPlaceholder')}
            rules={[{ required: true, message: t('forceChange.required') }]}
          />
          <Button htmlType="submit" type="primary" theme="solid" block loading={submitting}>
            {t('forceChange.submit')}
          </Button>
        </Form>
      </Card>
    </div>
  );
}
