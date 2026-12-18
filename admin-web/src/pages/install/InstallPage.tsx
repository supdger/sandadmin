import { useEffect, useMemo, useRef, useState } from 'react';

import {
  Banner,
  Button,
  Card,
  Descriptions,
  Form,
  Progress,
  Steps,
  Typography,
} from '@douyinfe/semi-ui';
import { IconSemiLogo, IconTickCircle } from '@douyinfe/semi-icons';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';
import { z } from 'zod';

import { getInstallStatus, startInstall } from '@/api/install';
import { getJob, type JobRun } from '@/api/jobs';
import { ErrorState } from '@/components/ErrorState';
import { Loading } from '@/components/Loading';
import { ResultPage } from '@/components/ResultPage';
import { SystemErrorNotice } from '@/components/SystemErrorNotice';
import { env } from '@/config/env';
import { apiGet, ApiError } from '@/lib/apiClient';

interface EnvCheckItem {
  key: string;
  name: string;
  ok: boolean;
  detail: string;
}

interface InstallDraft {
  adminUsername: string;
  adminNickname: string;
  adminPassword: string;
  /** Kept only so stepping back restores the confirm field; never sent to the API. */
  adminConfirmPassword: string;
  siteName: string;
}

const STEP_ENV = 0;
const STEP_ADMIN = 1;
const STEP_SITE = 2;
const STEP_CONFIRM = 3;

// Fixed install-time admin password rule: at least 10 chars including one
// letter and one digit. No mixed-case or symbol requirement.
const ADMIN_PASSWORD_MIN_LENGTH = 10;
const PASSWORD_LETTER_RE = /[A-Za-z]/;
const PASSWORD_DIGIT_RE = /\d/;

function isCompliantAdminPassword(value: string): boolean {
  return (
    value.length >= ADMIN_PASSWORD_MIN_LENGTH &&
    PASSWORD_LETTER_RE.test(value) &&
    PASSWORD_DIGIT_RE.test(value)
  );
}

// Mirrors the mock handler's key so a reload can resume the progress view.
const JOB_STORAGE_KEY = 'mock.installJobId';

function readStoredJobId(): string | null {
  try {
    return window.localStorage.getItem(JOB_STORAGE_KEY);
  } catch {
    return null;
  }
}

function storeJobId(jobId: string | null): void {
  try {
    if (jobId) {
      window.localStorage.setItem(JOB_STORAGE_KEY, jobId);
    } else {
      window.localStorage.removeItem(JOB_STORAGE_KEY);
    }
  } catch {
    // storage unavailable — resume-after-reload just won't work
  }
}

export default function InstallPage() {
  const { t } = useTranslation('install');
  const navigate = useNavigate();

  const statusQuery = useQuery({
    queryKey: ['install', 'status'],
    queryFn: getInstallStatus,
    retry: false,
  });

  const [current, setCurrent] = useState(STEP_ENV);
  const [draft, setDraft] = useState<InstallDraft>({
    adminUsername: '',
    adminNickname: '',
    adminPassword: '',
    adminConfirmPassword: '',
    siteName: env.appName,
  });
  const [jobId, setJobId] = useState<string | null>(() => readStoredJobId());
  const [startError, setStartError] = useState<unknown>(null);
  const [starting, setStarting] = useState(false);
  // Live copy of the admin-step form values, used to gate the next button.
  const [adminValues, setAdminValues] = useState<Record<string, unknown>>({});

  const envQuery = useQuery({
    queryKey: ['install', 'environment'],
    queryFn: () => apiGet<EnvCheckItem[]>('/install/environment'),
    enabled: current === STEP_ENV,
    retry: false,
  });

  const jobQuery = useQuery({
    queryKey: ['install', 'job', jobId],
    queryFn: () => getJob(jobId as string),
    enabled: Boolean(jobId),
    refetchInterval: (query) => {
      const status = query.state.data?.status;
      return status === 'success' || status === 'failed' ? false : 1000;
    },
  });

  const job: JobRun | undefined = jobQuery.data;

  useEffect(() => {
    if (job?.status === 'success') {
      storeJobId(null);
      navigate('/result/success', {
        replace: true,
        state: {
          title: t('result.title'),
          description: t('result.description'),
          next: '/login',
        },
      });
    }
  }, [job?.status, navigate, t]);

  const adminSchema = useMemo(
    () =>
      z
        .object({
          adminUsername: z.string().trim().min(1, t('admin.required')),
          adminNickname: z.string().trim().min(1, t('admin.required')),
          adminPassword: z
            .string()
            .min(1, t('admin.required'))
            .refine(isCompliantAdminPassword, t('admin.passwordRule')),
          confirmPassword: z.string().min(1, t('admin.required')),
        })
        .refine((d) => d.adminPassword === d.confirmPassword, {
          path: ['confirmPassword'],
          message: t('admin.mismatch'),
        }),
    [t],
  );

  const adminFormApi = useRef<FormApi<Record<string, unknown>> | null>(null);
  const siteFormApi = useRef<FormApi<Record<string, unknown>> | null>(null);

  const beginInstall = async () => {
    setStartError(null);
    setStarting(true);
    try {
      const { jobId: nextJobId } = await startInstall({
        adminUsername: draft.adminUsername,
        adminPassword: draft.adminPassword,
        adminNickname: draft.adminNickname,
        siteName: draft.siteName.trim() || undefined,
      });
      storeJobId(nextJobId);
      setJobId(nextJobId);
    } catch (e) {
      setStartError(e);
    } finally {
      setStarting(false);
    }
  };

  // The admin form remounts with initValues from the draft on every visit;
  // re-sync the tracked values so the disabled state matches what is shown.
  const goToStep = (step: number) => {
    if (step === STEP_ADMIN) {
      setAdminValues({
        adminUsername: draft.adminUsername,
        adminNickname: draft.adminNickname,
        adminPassword: draft.adminPassword,
        confirmPassword: draft.adminConfirmPassword,
      });
    }
    setCurrent(step);
  };

  if (statusQuery.isPending) {
    return <Loading fullPage />;
  }

  if (statusQuery.isError) {
    return (
      <ErrorState
        kind="500"
        error={statusQuery.error}
        showHome={false}
        onRetry={() => void statusQuery.refetch()}
      />
    );
  }

  if (statusQuery.data?.installed) {
    return (
      <div
        className="flex min-h-screen items-center justify-center"
        style={{ background: 'var(--semi-color-bg-0)' }}
      >
        <Card style={{ width: 560 }}>
          <ResultPage
            status="success"
            title={t('installed.title')}
            description={t('installed.description')}
            extra={
              <Button theme="solid" type="primary" onClick={() => navigate('/login')}>
                {t('installed.goLogin')}
              </Button>
            }
          />
        </Card>
      </div>
    );
  }

  const pageShell = (children: React.ReactNode) => (
    <div
      className="flex min-h-screen justify-center py-10"
      style={{ background: 'var(--semi-color-bg-0)' }}
    >
      <Card style={{ width: 640 }} shadows="hover">
        <div className="flex items-center gap-2 pb-4">
          {env.appLogo ? (
            <img src={env.appLogo} alt={env.appName} style={{ height: 36 }} />
          ) : (
            <IconSemiLogo size="large" style={{ color: 'var(--semi-color-primary)' }} />
          )}
          <div>
            <Typography.Title heading={5} style={{ margin: 0 }}>
              {t('title')}
            </Typography.Title>
            <Typography.Text type="secondary" size="small">
              {t('intro')}
            </Typography.Text>
          </div>
        </div>
        {children}
      </Card>
    </div>
  );

  // Progress view replaces the wizard once the job exists.
  if (jobId) {
    return pageShell(
      <div className="flex flex-col gap-4">
        <Typography.Title heading={5} style={{ margin: 0 }}>
          {t('progress.title')}
        </Typography.Title>
        <Typography.Text type="secondary" size="small" data-testid="job-stage">
          {job ? t('progress.stage', { stage: job.stage }) : t('progress.title')}
        </Typography.Text>
        <Progress percent={job?.progress ?? 0} showInfo aria-label="install-progress" />
        {jobQuery.isError ? (
          <SystemErrorNotice error={jobQuery.error} onRetry={() => void jobQuery.refetch()} />
        ) : null}
        {job?.status === 'failed' ? (
          <div className="flex flex-col gap-3">
            <Banner
              type="danger"
              fullMode={false}
              description={t('failed.reason', { reason: job.error ?? '' })}
              closeIcon={null}
            />
            <div>
              <Button
                theme="solid"
                type="primary"
                onClick={() => {
                  storeJobId(null);
                  setJobId(null);
                  setCurrent(STEP_CONFIRM);
                }}
              >
                {t('failed.retry')}
              </Button>
            </div>
          </div>
        ) : null}
      </div>,
    );
  }

  const envItems = envQuery.data ?? [];
  const envAllOk = envItems.length > 0 && envItems.every((item) => item.ok);

  const adminPasswordValue = String(adminValues.adminPassword ?? '');
  const adminConfirmValue = String(adminValues.confirmPassword ?? '');
  const adminPasswordInvalid =
    adminPasswordValue !== '' && !isCompliantAdminPassword(adminPasswordValue);
  const adminPasswordsMismatch =
    adminPasswordValue !== '' &&
    adminConfirmValue !== '' &&
    adminPasswordValue !== adminConfirmValue;
  const adminPasswordReady =
    isCompliantAdminPassword(adminPasswordValue) && adminPasswordValue === adminConfirmValue;

  return pageShell(
    <div className="flex flex-col gap-6">
      <Steps current={current} type="basic" size="small">
        <Steps.Step title={t('steps.env')} />
        <Steps.Step title={t('steps.admin')} />
        <Steps.Step title={t('steps.site')} />
        <Steps.Step title={t('steps.confirm')} />
      </Steps>

      {current === STEP_ENV ? (
        <div className="flex flex-col gap-4">
          {envQuery.isPending ? (
            <Typography.Text type="secondary">{t('env.checking')}</Typography.Text>
          ) : (
            <ul className="m-0 flex flex-col gap-2" style={{ listStyle: 'none', padding: 0 }}>
              {envItems.map((item) => (
                <li key={item.key} className="flex items-center gap-2">
                  <IconTickCircle
                    style={{
                      color: item.ok
                        ? 'var(--semi-color-success)'
                        : 'var(--semi-color-danger)',
                    }}
                  />
                  <Typography.Text>{item.name}</Typography.Text>
                  <Typography.Text type="secondary" size="small">
                    {item.detail}
                  </Typography.Text>
                </li>
              ))}
            </ul>
          )}
          {envQuery.isError ? (
            <SystemErrorNotice
              error={envQuery.error}
              onRetry={() => void envQuery.refetch()}
              fallback={
                <Banner
                  type="danger"
                  fullMode={false}
                  description={t('env.failed')}
                  closeIcon={null}
                />
              }
            />
          ) : null}
          {envAllOk ? (
            <Typography.Text type="success" size="small">
              {t('env.ready')}
            </Typography.Text>
          ) : null}
          <div className="flex justify-between">
            <Button onClick={() => void envQuery.refetch()}>{t('env.retry')}</Button>
            <Button
              theme="solid"
              type="primary"
              disabled={!envAllOk}
              onClick={() => goToStep(STEP_ADMIN)}
            >
              {t('actions.next')}
            </Button>
          </div>
        </div>
      ) : null}

      {current === STEP_ADMIN ? (
        <div className="flex flex-col gap-4">
          <Typography.Text type="secondary" size="small">
            {t('admin.tip')}
          </Typography.Text>
          <Form
            initValues={{
              adminUsername: draft.adminUsername,
              adminNickname: draft.adminNickname,
              adminPassword: draft.adminPassword,
              confirmPassword: draft.adminConfirmPassword,
            }}
            onValueChange={(values) => {
              // Semi mutates formState.values in place — copy so React sees a
              // new reference and re-renders the disabled state.
              setAdminValues({ ...(values as Record<string, unknown>) });
            }}
            getFormApi={(api) => {
              adminFormApi.current = api as unknown as FormApi<Record<string, unknown>>;
            }}
            onSubmit={(values) => {
              const parsed = adminSchema.safeParse(values as Record<string, unknown>);
              if (!parsed.success) {
                const shown = new Set<string>();
                for (const issue of parsed.error.issues) {
                  const field = String(issue.path[0]);
                  if (!shown.has(field)) {
                    shown.add(field);
                    adminFormApi.current?.setError(field, issue.message);
                  }
                }
                return;
              }
              setDraft((d) => ({
                ...d,
                adminUsername: parsed.data.adminUsername,
                adminNickname: parsed.data.adminNickname,
                adminPassword: parsed.data.adminPassword,
                adminConfirmPassword: parsed.data.confirmPassword,
              }));
              setCurrent(STEP_SITE);
            }}
          >
            <Form.Input
              field="adminUsername"
              label={t('admin.username')}
              placeholder={t('admin.usernamePlaceholder')}
              rules={[{ required: true, message: t('admin.required') }]}
            />
            <Form.Input
              field="adminNickname"
              label={t('admin.nickname')}
              placeholder={t('admin.nicknamePlaceholder')}
              rules={[{ required: true, message: t('admin.required') }]}
            />
            <Form.Input
              field="adminPassword"
              type="password"
              label={t('admin.password')}
              placeholder={t('admin.passwordPlaceholder')}
              // Live rule check runs while typing (submit stays disabled), so
              // the error border has to come from validateStatus, not form state.
              validateStatus={adminPasswordInvalid ? 'error' : undefined}
              extraText={
                adminPasswordInvalid ? (
                  <Typography.Text type="danger" size="small">
                    {t('admin.passwordRule')}
                  </Typography.Text>
                ) : (
                  t('admin.passwordRule')
                )
              }
              rules={[{ required: true, message: t('admin.required') }]}
            />
            <Form.Input
              field="confirmPassword"
              type="password"
              label={t('admin.confirmPassword')}
              placeholder={t('admin.confirmPasswordPlaceholder')}
              validateStatus={adminPasswordsMismatch ? 'error' : undefined}
              extraText={
                adminPasswordsMismatch ? (
                  <Typography.Text type="danger" size="small">
                    {t('admin.mismatch')}
                  </Typography.Text>
                ) : undefined
              }
              rules={[{ required: true, message: t('admin.required') }]}
            />
            <div className="flex justify-between pt-2">
              <Button onClick={() => setCurrent(STEP_ENV)}>{t('actions.prev')}</Button>
              <Button
                htmlType="submit"
                theme="solid"
                type="primary"
                disabled={!adminPasswordReady}
              >
                {t('actions.next')}
              </Button>
            </div>
          </Form>
        </div>
      ) : null}

      {current === STEP_SITE ? (
        <div className="flex flex-col gap-4">
          <Typography.Text type="secondary" size="small">
            {t('site.tip')}
          </Typography.Text>
          <Form
            initValues={{ siteName: draft.siteName }}
            getFormApi={(api) => {
              siteFormApi.current = api as unknown as FormApi<Record<string, unknown>>;
            }}
            onSubmit={(values) => {
              const siteName = String(
                (values as Record<string, unknown>).siteName ?? '',
              ).trim();
              setDraft((d) => ({ ...d, siteName: siteName || env.appName }));
              setCurrent(STEP_CONFIRM);
            }}
          >
            <Form.Input
              field="siteName"
              label={t('site.siteName')}
              placeholder={t('site.siteNamePlaceholder')}
            />
            <div className="flex justify-between pt-2">
              <Button onClick={() => goToStep(STEP_ADMIN)}>{t('actions.prev')}</Button>
              <Button htmlType="submit" theme="solid" type="primary">
                {t('actions.next')}
              </Button>
            </div>
          </Form>
        </div>
      ) : null}

      {current === STEP_CONFIRM ? (
        <div className="flex flex-col gap-4">
          <Typography.Text type="secondary" size="small">
            {t('confirm.tip')}
          </Typography.Text>
          <Descriptions
            data={[
              { key: t('confirm.adminUsername'), value: draft.adminUsername },
              { key: t('confirm.adminNickname'), value: draft.adminNickname },
              {
                key: t('confirm.siteName'),
                value: draft.siteName || t('confirm.siteNameDefault'),
              },
            ]}
          />
          {startError ? (
            <SystemErrorNotice
              error={startError}
              onRetry={() => void beginInstall()}
              fallback={
                <Banner
                  type="danger"
                  fullMode={false}
                  description={
                    startError instanceof ApiError ? startError.message : t('failed.title')
                  }
                  closeIcon={null}
                />
              }
            />
          ) : null}
          <div className="flex justify-between">
            <Button onClick={() => setCurrent(STEP_SITE)}>{t('actions.prev')}</Button>
            <Button
              theme="solid"
              type="primary"
              loading={starting}
              onClick={() => void beginInstall()}
            >
              {t('confirm.start')}
            </Button>
          </div>
        </div>
      ) : null}
    </div>,
  );
}
