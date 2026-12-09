import { useMemo, useRef, useState } from 'react';

import { Banner, Button, Card, Form, Toast, Typography } from '@douyinfe/semi-ui';
import { IconSemiLogo, IconTickCircle } from '@douyinfe/semi-icons';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Navigate, useNavigate } from 'react-router';
import { z } from 'zod';

import { getPasswordPolicy, PASSWORD_POLICY_QUERY_KEY } from '@/api/v1/security';
import { changePassword } from '@/api/v1/profile';
import { Loading } from '@/components/Loading';
import { env } from '@/config/env';
import { useMe } from '@/hooks/useMe';
import { isAdminApiError } from '@/lib/adminClient';
import { clearToken, getToken, setToken } from '@/lib/authToken';
import { PATH_LOGIN } from '@/routes/paths';
import { PasswordStrengthMeter } from '../components/PasswordStrengthMeter';

function mapServerField(field: string): string {
  return field === 'old_password' ? 'oldPassword' : field === 'new_password' ? 'newPassword' : field;
}

/** 强制改密拦截页：口令规则来自服务端，提交前做一致性与强度即时反馈。 */
export default function ForceChangePasswordPage() {
  const { t } = useTranslation('security');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const token = getToken();
  const me = useMe();
  const policyQuery = useQuery({ queryKey: PASSWORD_POLICY_QUERY_KEY, queryFn: getPasswordPolicy });
  const formApi = useRef<FormApi<Record<string, unknown>> | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [newPassword, setNewPassword] = useState('');

  const policy = policyQuery.data;
  const schema = useMemo(() => {
    if (!policy) return null;
    return z
      .object({
        oldPassword: z.string().min(1, t('forceChange.required')),
        newPassword: z
          .string()
          .min(policy.min_length, t('password.rules.minLength', { count: policy.min_length }))
          .max(128, t('password.rules.maxLength'))
          .refine((value) => !policy.require_letter || /[A-Za-z]/.test(value), t('password.rules.letter'))
          .refine((value) => !policy.require_digit || /\d/.test(value), t('password.rules.digit')),
        confirmPassword: z.string().min(1, t('forceChange.required')),
      })
      .refine((data) => data.newPassword === data.confirmPassword, {
        path: ['confirmPassword'],
        message: t('forceChange.mismatch'),
      });
  }, [policy, t]);

  if (!token) {
    return <Navigate to={PATH_LOGIN} replace />;
  }
  if (me.isPending || policyQuery.isPending) {
    return <Loading fullPage />;
  }
  if (me.isError) {
    clearToken();
    return <Navigate to={PATH_LOGIN} replace />;
  }

  const handleSubmit = async (values: Record<string, unknown>) => {
    if (!schema) return;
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
      const result = await changePassword({
        old_password: parsed.data.oldPassword,
        new_password: parsed.data.newPassword,
      });
      if (typeof result.token === 'string' && result.token !== '') {
        setToken(result.token);
      } else {
        clearToken();
      }
      queryClient.clear();
      Toast.success(t('forceChange.success'));
      navigate(typeof result.token === 'string' && result.token !== '' ? '/' : PATH_LOGIN, { replace: true });
    } catch (e) {
      setError(isAdminApiError(e) ? e.message : t('common:errors.system.message'));
      if (isAdminApiError(e) && e.fields) {
        for (const [field, messages] of Object.entries(e.fields)) {
          formApi.current?.setError(mapServerField(field), messages[0] ?? '');
        }
      }
    } finally {
      setSubmitting(false);
    }
  };

  const rules = policy
    ? [
        t('password.rules.minLength', { count: policy.min_length }),
        ...(policy.require_letter ? [t('password.rules.letter')] : []),
        ...(policy.require_digit ? [t('password.rules.digit')] : []),
        ...(policy.forbid_weak ? [t('password.rules.notWeak')] : []),
        ...(policy.forbid_same_as_previous > 0
          ? [t('password.rules.history', { count: policy.forbid_same_as_previous })]
          : []),
        ...(policy.rotation_enabled ? [t('password.rules.expireDays', { count: policy.expire_days })] : []),
      ]
    : [];

  return (
    <div className="flex min-h-screen items-center justify-center" style={{ background: 'var(--semi-color-bg-0)' }}>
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
            {policy?.password_expired ? t('forceChange.expiredDescription') : t('forceChange.description')}
          </Typography.Text>
        </div>
        {policy ? (
          <div className="pb-4">
            <Typography.Text strong size="small">{t('forceChange.policyTitle')}</Typography.Text>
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
        {error ? <Banner type="danger" fullMode={false} description={error} style={{ marginBottom: 12 }} closeIcon={null} /> : null}
        <Form
          onSubmit={(values) => void handleSubmit(values as Record<string, unknown>)}
          getFormApi={(api) => {
            formApi.current = api as FormApi<Record<string, unknown>>;
          }}
        >
          <Form.Input
            field="oldPassword"
            type="password"
            label={t('forceChange.oldPassword')}
            placeholder={t('forceChange.oldPasswordPlaceholder')}
            rules={[{ required: true, message: t('forceChange.required') }]}
          />
          <Form.Input
            field="newPassword"
            type="password"
            label={t('forceChange.newPassword')}
            placeholder={t('forceChange.newPasswordPlaceholder')}
            rules={[{ required: true, message: t('forceChange.required') }]}
            onChange={(value) => setNewPassword(value)}
          />
          <div className="-mt-3 pb-3">
            <PasswordStrengthMeter password={newPassword} policy={policy} />
          </div>
          <Form.Input
            field="confirmPassword"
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
