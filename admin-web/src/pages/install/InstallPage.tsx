import { useEffect, useMemo, useState } from 'react';

import {
  Banner,
  Button,
  Card,
  Descriptions,
  Input,
  Select,
  Steps,
  Typography,
} from '@douyinfe/semi-ui';
import { IconAlertTriangle, IconSemiLogo, IconTickCircle } from '@douyinfe/semi-icons';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';

import {
  getEnvironmentCheck,
  getInstallStatus,
  installSystem,
  testDatabase,
  type DatabaseInput,
} from '@/api/install';
import { ErrorState } from '@/components/ErrorState';
import { Loading } from '@/components/Loading';
import { ResultPage } from '@/components/ResultPage';
import { SystemErrorNotice } from '@/components/SystemErrorNotice';
import { env } from '@/config/env';
import { isAdminApiError } from '@/lib/adminClient';

interface InstallDraft extends DatabaseInput {
  setup_token: string;
  site_origin: string;
  admin_username: string;
  admin_phone: string;
  admin_nickname: string;
  admin_password: string;
  confirm_password: string;
}

const STEP_ENV = 0;
const STEP_FORM = 1;
const STEP_FINISH = 2;

const USERNAME_RE = /^[A-Za-z0-9_]{4,20}$/;
const PHONE_RE = /^1\d{10}$/;
const PASSWORD_LETTER_RE = /[A-Za-z]/;
const PASSWORD_DIGIT_RE = /\d/;

function validPassword(value: string): boolean {
  return value.length >= 12 && PASSWORD_LETTER_RE.test(value) && PASSWORD_DIGIT_RE.test(value);
}

function validSiteOrigin(value: string): boolean {
  const trimmed = value.trim();
  if (trimmed === '') {
    return false;
  }
  try {
    const parsed = new URL(trimmed);
    return (
      (parsed.protocol === 'http:' || parsed.protocol === 'https:') &&
      parsed.origin === trimmed &&
      parsed.username === '' &&
      parsed.password === ''
    );
  } catch {
    return false;
  }
}

function defaultSiteOrigin(): string {
  if (typeof window !== 'undefined' && validSiteOrigin(window.location.origin)) {
    return window.location.origin;
  }
  return 'http://127.0.0.1:8791';
}

function databaseInput(draft: InstallDraft): DatabaseInput {
  return {
    db_type: draft.db_type,
    db_host: draft.db_host.trim(),
    db_port: draft.db_port.trim(),
    db_name: draft.db_name.trim(),
    db_user: draft.db_user.trim(),
    db_password: draft.db_password,
  };
}

function databaseFingerprint(input: DatabaseInput): string {
  return JSON.stringify(input);
}

export default function InstallPage() {
  const { t } = useTranslation('install');
  const navigate = useNavigate();

  const [submittedToken, setSubmittedToken] = useState('');
  const statusQuery = useQuery({
    queryKey: ['install', 'status', submittedToken],
    queryFn: () => getInstallStatus(submittedToken || undefined),
    retry: false,
  });

  const [current, setCurrent] = useState(STEP_ENV);
  const [draft, setDraft] = useState<InstallDraft>({
    setup_token: '',
    site_origin: defaultSiteOrigin(),
    db_type: 'pgsql',
    db_host: '127.0.0.1',
    db_port: '5432',
    db_name: 'sandadmin',
    db_user: 'sandadmin',
    db_password: '',
    admin_username: 'admin',
    admin_phone: '',
    admin_nickname: '',
    admin_password: '',
    confirm_password: '',
  });
  const [testState, setTestState] = useState<{
    status: 'idle' | 'testing' | 'success' | 'error';
    fingerprint: string;
    message: string;
  }>({ status: 'idle', fingerprint: '', message: '' });
  const [installError, setInstallError] = useState<string | null>(null);
  const [installing, setInstalling] = useState(false);
  const [installDone, setInstallDone] = useState(false);
  const [restartNeeded, setRestartNeeded] = useState(false);
  const [finishMessage, setFinishMessage] = useState('');

  const envQuery = useQuery({
    queryKey: ['install', 'environment', submittedToken],
    queryFn: () => getEnvironmentCheck(submittedToken || undefined),
    enabled: current === STEP_ENV && statusQuery.data?.installed === false,
    retry: false,
  });

  useEffect(() => {
    if (statusQuery.data?.installed === true) {
      navigate('/login', { replace: true });
    }
  }, [navigate, statusQuery.data?.installed]);

  useEffect(() => {
    if (!installDone || restartNeeded) {
      return undefined;
    }
    const timer = window.setTimeout(() => navigate('/login', { replace: true }), 1200);
    return () => window.clearTimeout(timer);
  }, [installDone, navigate, restartNeeded]);

  const dbInput = useMemo(() => databaseInput(draft), [draft]);
  const fingerprint = useMemo(() => databaseFingerprint(dbInput), [dbInput]);

  const portNumber = Number(dbInput.db_port);
  const databaseValid =
    dbInput.db_host !== '' &&
    /^\d+$/.test(dbInput.db_port) &&
    portNumber >= 1 &&
    portNumber <= 65535 &&
    dbInput.db_name !== '' &&
    dbInput.db_user !== '';
  const tokenValid = draft.setup_token.trim() !== '';
  const siteOriginValid = validSiteOrigin(draft.site_origin);
  const usernameValid = USERNAME_RE.test(draft.admin_username.trim());
  const phoneValid = PHONE_RE.test(draft.admin_phone.trim());
  const nicknameValid =
    draft.admin_nickname.trim().length >= 1 && draft.admin_nickname.trim().length <= 20;
  const passwordValid = validPassword(draft.admin_password);
  const confirmMatches = draft.admin_password === draft.confirm_password;
  const adminValid = usernameValid && phoneValid && nicknameValid && passwordValid && confirmMatches;
  const connectionTested = testState.status === 'success' && testState.fingerprint === fingerprint;
  const canContinue = tokenValid && siteOriginValid && databaseValid && adminValid && connectionTested;

  const updateDraft = (patch: Partial<InstallDraft>) => {
    setDraft((old) => ({ ...old, ...patch }));
  };

  const changeDatabaseType = (value: unknown) => {
    const nextType = String(value) === 'mysql' ? 'mysql' : 'pgsql';
    setDraft((old) => {
      const usesDefaultPort = old.db_port === '3306' || old.db_port === '5432';
      return {
        ...old,
        db_type: nextType,
        db_port: usesDefaultPort ? (nextType === 'mysql' ? '3306' : '5432') : old.db_port,
      };
    });
  };

  const runConnectionTest = async () => {
    setTestState({ status: 'testing', fingerprint, message: '' });
    try {
      const result = await testDatabase(dbInput, draft.setup_token.trim());
      setTestState({
        status: 'success',
        fingerprint,
        message: t('database.testOk', { driver: result.driver, version: result.server_version }),
      });
    } catch (error) {
      setTestState({
        status: 'error',
        fingerprint,
        message: isAdminApiError(error) ? error.message : t('database.invalid'),
      });
    }
  };

  const beginInstall = async () => {
    setInstallError(null);
    setInstalling(true);
    try {
      const result = await installSystem(
        {
          ...dbInput,
          site_origin: draft.site_origin.trim(),
          admin_username: draft.admin_username.trim(),
          admin_phone: draft.admin_phone.trim(),
          admin_nickname: draft.admin_nickname.trim(),
          admin_password: draft.admin_password,
        },
        draft.setup_token.trim(),
      );
      setRestartNeeded(!result.reload_signaled);
      setFinishMessage(result.message);
      setInstallDone(true);
    } catch (error) {
      setInstallError(isAdminApiError(error) ? error.message : t('finish.failed'));
    } finally {
      setInstalling(false);
    }
  };

  const shell = (children: React.ReactNode) => (
    <div className="flex min-h-screen justify-center py-10" style={{ background: 'var(--semi-color-bg-0)' }}>
      <Card style={{ width: 720 }} shadows="hover">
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

  const tokenRequiredByStatus =
    statusQuery.isError &&
    isAdminApiError(statusQuery.error) &&
    statusQuery.error.code === 'SETUP_TOKEN_INVALID';
  const tokenRequiredByEnv =
    envQuery.isError &&
    isAdminApiError(envQuery.error) &&
    envQuery.error.code === 'SETUP_TOKEN_INVALID';

  const submitRecoveryToken = () => {
    const trimmed = draft.setup_token.trim();
    if (trimmed === '') {
      return;
    }
    if (trimmed === submittedToken) {
      void statusQuery.refetch();
      if (tokenRequiredByEnv) {
        void envQuery.refetch();
      }
      return;
    }
    setSubmittedToken(trimmed);
  };

  if (statusQuery.isPending) {
    return <Loading fullPage />;
  }

  if (tokenRequiredByStatus || tokenRequiredByEnv) {
    const tokenError = tokenRequiredByStatus ? statusQuery.error : envQuery.error;
    return shell(
      <div className="flex flex-col gap-4">
        <div>
          <Typography.Title heading={6} style={{ margin: '0 0 4px' }}>
            {t('recovery.title')}
          </Typography.Title>
          <Typography.Text type="secondary" size="small">
            {t('recovery.description')}
          </Typography.Text>
        </div>
        {submittedToken !== '' && isAdminApiError(tokenError) ? (
          <Banner type="danger" fullMode={false} description={tokenError.message} closeIcon={null} />
        ) : null}
        <label className="flex flex-col gap-1">
          <Typography.Text strong size="small">{t('security.token')}</Typography.Text>
          <Input
            value={draft.setup_token}
            placeholder={t('security.tokenPlaceholder')}
            onChange={(value) => updateDraft({ setup_token: value })}
          />
          {draft.setup_token.trim() === '' ? (
            <Typography.Text type="danger" size="small">{t('security.tokenRule')}</Typography.Text>
          ) : null}
        </label>
        <div className="flex justify-end">
          <Button
            theme="solid"
            type="primary"
            disabled={!tokenValid}
            loading={statusQuery.isFetching || envQuery.isFetching}
            onClick={submitRecoveryToken}
          >
            {t('recovery.submit')}
          </Button>
        </div>
      </div>,
    );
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
      <div className="flex min-h-screen items-center justify-center" style={{ background: 'var(--semi-color-bg-0)' }}>
        <Card style={{ width: 560 }}>
          <ResultPage
            status="success"
            title={t('installed.title')}
            description={t('installed.description')}
            extra={
              <Button theme="solid" type="primary" onClick={() => navigate('/login', { replace: true })}>
                {t('installed.goLogin')}
              </Button>
            }
          />
        </Card>
      </div>
    );
  }

  const envItems = envQuery.data?.items ?? [];
  const envAllOk = envQuery.data?.passed === true;

  if (installDone) {
    return shell(
      <ResultPage
        status={restartNeeded ? 'warning' : 'success'}
        title={restartNeeded ? t('finish.restartTitle') : t('finish.successTitle')}
        description={restartNeeded ? finishMessage || t('finish.restartDescription') : t('finish.successDescription')}
        extra={
          <Button theme="solid" type="primary" onClick={() => navigate('/login', { replace: true })}>
            {restartNeeded ? t('finish.restartedLogin') : t('finish.goLogin')}
          </Button>
        }
      />,
    );
  }

  const fieldError = (show: boolean, message: string) =>
    show ? (
      <Typography.Text type="danger" size="small">
        {message}
      </Typography.Text>
    ) : null;

  return shell(
    <div className="flex flex-col gap-6">
      <Steps current={current} type="basic" size="small">
        <Steps.Step title={t('steps.env')} />
        <Steps.Step title={t('steps.data')} />
        <Steps.Step title={t('steps.finish')} />
      </Steps>

      {current === STEP_ENV ? (
        <div className="flex flex-col gap-4">
          {envQuery.isPending ? (
            <Typography.Text type="secondary">{t('env.checking')}</Typography.Text>
          ) : (
            <ul className="m-0 flex flex-col gap-2" style={{ listStyle: 'none', padding: 0 }}>
              {envItems.map((item) => (
                <li key={item.key} className="flex items-center gap-2">
                  {item.ok ? (
                    <IconTickCircle style={{ color: 'var(--semi-color-success)' }} />
                  ) : (
                    <IconAlertTriangle style={{ color: 'var(--semi-color-danger)' }} />
                  )}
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
              fallback={<Banner type="danger" fullMode={false} description={t('env.failed')} closeIcon={null} />}
            />
          ) : null}
          {envQuery.data && !envAllOk ? (
            <Banner type="warning" fullMode={false} description={t('env.failed')} closeIcon={null} />
          ) : null}
          {envAllOk ? (
            <Typography.Text type="success" size="small">
              {t('env.ready')}
            </Typography.Text>
          ) : null}
          <div className="flex justify-between">
            <Button onClick={() => void envQuery.refetch()}>{t('env.retry')}</Button>
            <Button theme="solid" type="primary" disabled={!envAllOk} onClick={() => setCurrent(STEP_FORM)}>
              {t('actions.next')}
            </Button>
          </div>
        </div>
      ) : null}

      {current === STEP_FORM ? (
        <div className="flex flex-col gap-5">
          <div>
            <Typography.Title heading={6} style={{ margin: '0 0 4px' }}>
              {t('security.title')}
            </Typography.Title>
            <Typography.Text type="secondary" size="small">
              {t('security.tip')}
            </Typography.Text>
          </div>
          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('security.token')}</Typography.Text>
              <Input value={draft.setup_token} placeholder={t('security.tokenPlaceholder')} onChange={(value) => updateDraft({ setup_token: value })} />
              {fieldError(!tokenValid, t('security.tokenRule'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('security.siteOrigin')}</Typography.Text>
              <Input value={draft.site_origin} placeholder={t('security.siteOriginPlaceholder')} onChange={(value) => updateDraft({ site_origin: value })} />
              {fieldError(!siteOriginValid, t('security.siteOriginRule'))}
            </label>
          </div>

          <div>
            <Typography.Title heading={6} style={{ margin: '0 0 4px' }}>
              {t('database.title')}
            </Typography.Title>
            <Typography.Text type="secondary" size="small">
              {t('database.tip')}
            </Typography.Text>
          </div>
          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('database.type')}</Typography.Text>
              <Select value={draft.db_type} onChange={changeDatabaseType}>
                <Select.Option value="pgsql">{t('database.postgresql')}</Select.Option>
                <Select.Option value="mysql">{t('database.mysql')}</Select.Option>
              </Select>
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('database.host')}</Typography.Text>
              <Input value={draft.db_host} placeholder={t('database.hostPlaceholder')} onChange={(value) => updateDraft({ db_host: value })} />
              {fieldError(draft.db_host.trim() === '', t('admin.required'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('database.port')}</Typography.Text>
              <Input value={draft.db_port} placeholder={t('database.portPlaceholder')} onChange={(value) => updateDraft({ db_port: value })} />
              {fieldError(!/^\d+$/.test(draft.db_port.trim()) || Number(draft.db_port) < 1 || Number(draft.db_port) > 65535, '1-65535')}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('database.name')}</Typography.Text>
              <Input value={draft.db_name} placeholder={t('database.namePlaceholder')} onChange={(value) => updateDraft({ db_name: value })} />
              {fieldError(draft.db_name.trim() === '', t('admin.required'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('database.user')}</Typography.Text>
              <Input value={draft.db_user} placeholder={t('database.userPlaceholder')} onChange={(value) => updateDraft({ db_user: value })} />
              {fieldError(draft.db_user.trim() === '', t('admin.required'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('database.password')}</Typography.Text>
              <Input type="password" value={draft.db_password} placeholder={t('database.passwordPlaceholder')} onChange={(value) => updateDraft({ db_password: value })} />
            </label>
          </div>
          <Typography.Text type="secondary" size="small">
            {t('tls.cliOnlyTip')}
          </Typography.Text>
          <div className="flex flex-wrap items-center gap-3">
            <Button theme="solid" type="primary" disabled={!databaseValid || !tokenValid} loading={testState.status === 'testing'} onClick={() => void runConnectionTest()}>
              {testState.status === 'testing' ? t('database.testing') : t('database.test')}
            </Button>
            {connectionTested ? (
              <Typography.Text type="success" size="small">{testState.message}</Typography.Text>
            ) : (
              <Typography.Text type="secondary" size="small">{t('database.testNeeded')}</Typography.Text>
            )}
          </div>
          {testState.status === 'error' && testState.fingerprint === fingerprint ? (
            <Banner type="danger" fullMode={false} description={testState.message} closeIcon={null} />
          ) : null}

          <div>
            <Typography.Title heading={6} style={{ margin: '0 0 4px' }}>
              {t('admin.title')}
            </Typography.Title>
            <Typography.Text type="secondary" size="small">
              {t('admin.tip')}
            </Typography.Text>
          </div>
          <div className="grid grid-cols-1 gap-4 md:grid-cols-2">
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('admin.username')}</Typography.Text>
              <Input value={draft.admin_username} placeholder={t('admin.usernamePlaceholder')} onChange={(value) => updateDraft({ admin_username: value })} />
              {fieldError(draft.admin_username !== '' && !usernameValid, t('admin.usernameRule'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('admin.phone')}</Typography.Text>
              <Input value={draft.admin_phone} placeholder={t('admin.phonePlaceholder')} onChange={(value) => updateDraft({ admin_phone: value })} />
              {fieldError(draft.admin_phone !== '' && !phoneValid, t('admin.phoneRule'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('admin.nickname')}</Typography.Text>
              <Input value={draft.admin_nickname} placeholder={t('admin.nicknamePlaceholder')} onChange={(value) => updateDraft({ admin_nickname: value })} />
              {fieldError(draft.admin_nickname !== '' && !nicknameValid, t('admin.required'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('admin.password')}</Typography.Text>
              <Input type="password" value={draft.admin_password} placeholder={t('admin.passwordPlaceholder')} onChange={(value) => updateDraft({ admin_password: value })} />
              {fieldError(draft.admin_password !== '' && !passwordValid, t('admin.passwordRule'))}
            </label>
            <label className="flex flex-col gap-1">
              <Typography.Text strong size="small">{t('admin.confirmPassword')}</Typography.Text>
              <Input type="password" value={draft.confirm_password} placeholder={t('admin.confirmPasswordPlaceholder')} onChange={(value) => updateDraft({ confirm_password: value })} />
              {fieldError(draft.confirm_password !== '' && !confirmMatches, t('admin.mismatch'))}
            </label>
          </div>
          <div className="flex justify-between pt-2">
            <Button onClick={() => setCurrent(STEP_ENV)}>{t('actions.prev')}</Button>
            <Button theme="solid" type="primary" disabled={!canContinue} onClick={() => setCurrent(STEP_FINISH)}>
              {t('actions.next')}
            </Button>
          </div>
        </div>
      ) : null}

      {current === STEP_FINISH ? (
        <div className="flex flex-col gap-4">
          <Typography.Text type="secondary" size="small">
            {t('finish.tip')}
          </Typography.Text>
          <Descriptions
            data={[
              { key: t('finish.siteOrigin'), value: draft.site_origin.trim() },
              { key: t('finish.databaseType'), value: draft.db_type === 'mysql' ? 'MySQL' : 'PostgreSQL' },
              { key: t('finish.databaseHost'), value: `${draft.db_host}:${draft.db_port}` },
              { key: t('finish.databaseName'), value: draft.db_name },
              { key: t('finish.adminUsername'), value: draft.admin_username },
              { key: t('finish.adminNickname'), value: draft.admin_nickname },
            ]}
          />
          {installError ? (
            <Banner type="danger" fullMode={false} description={installError} closeIcon={null} />
          ) : null}
          {installing ? (
            <Typography.Text type="secondary" size="small">{t('finish.installing')}</Typography.Text>
          ) : null}
          <div className="flex justify-between">
            <Button disabled={installing} onClick={() => setCurrent(STEP_FORM)}>{t('actions.prev')}</Button>
            <Button theme="solid" type="primary" loading={installing} onClick={() => void beginInstall()}>
              {installError ? t('finish.retry') : t('finish.start')}
            </Button>
          </div>
        </div>
      ) : null}
    </div>,
  );
}
