import { useEffect, useMemo, useRef, useState } from 'react';

import {
  Banner,
  Button,
  Card,
  Input,
  Modal,
  SideSheet,
  Skeleton,
  Tabs,
  Tag,
  Toast,
  Tooltip,
  Typography,
} from '@douyinfe/semi-ui';
import { IconSearch, IconUpload } from '@douyinfe/semi-icons';
import { IllustrationNoAccess } from '@douyinfe/semi-illustrations';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  disablePlugin,
  enablePlugin,
  getPlugin,
  getPluginRuntimeManifest,
  getPluginsOverview,
  installPlugin,
  listInstalledPlugins,
  listMarketPlugins,
  sha256HexBytes,
  uninstallPlugin,
  upgradeAllPlugins,
  upgradePlugin,
  uploadPluginPackage,
  type Plugin,
  type PluginDatabaseDriver,
  PLUGIN_ERROR_CODES,
  type PluginMarketItem,
  type SudoOperation,
} from '@/api/v1/plugins';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useMe } from '@/hooks/useMe';
import { isAdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { isBusyError, isPermissionRevoked, showPermissionRevoked } from '../lifecycleShared';
import { SudoConfirmModal, type SudoChallengeTarget } from './SudoConfirmModal';
import {
  compatibilityOf,
  isPluginEnabled,
  isRequestRunning,
  optionalDependencies,
  pluginHasDiagnostic,
  pluginNeedsRecovery,
  requiredDependencies,
} from './pluginView';
import { pluginCodeFromPackage } from './packageIdentity';
import { usePluginOperation } from './usePluginOperation';

const PLUGINS_QUERY_KEY = ['plugins'] as const;

type PluginTab = 'all' | 'installed' | 'upgradeable';
type ActionKind = 'install' | 'upgrade' | 'enable' | 'disable' | 'uninstall' | 'upload' | 'upgrade_all';

interface PluginAction {
  kind: ActionKind;
  code: string;
  name: string;
  targetVersion?: string | null;
  file?: File;
}

interface UninstallTarget {
  item: PluginMarketItem;
}

function firstMenuUrl(provides: Record<string, unknown> | null): string | null {
  if (!provides) return null;
  const menus = provides.menus;
  if (!Array.isArray(menus)) return null;
  for (const entry of menus) {
    if (
      typeof entry === 'object' &&
      entry !== null &&
      typeof (entry as { url?: unknown }).url === 'string' &&
      (entry as { url: string }).url.startsWith('/')
    ) {
      return (entry as { url: string }).url;
    }
  }
  return null;
}

function menuNames(provides: Record<string, unknown> | null): string[] {
  if (!provides) return [];
  const menus = provides.menus;
  if (!Array.isArray(menus)) return [];
  const names: string[] = [];
  for (const entry of menus) {
    if (typeof entry === 'object' && entry !== null && typeof (entry as { title?: unknown }).title === 'string') {
      names.push((entry as { title: string }).title);
    }
  }
  return names;
}

function sudoOperationOf(kind: ActionKind): SudoOperation | null {
  switch (kind) {
    case 'install':
      return 'plugin_install';
    case 'upgrade':
      return 'plugin_upgrade';
    case 'enable':
      return 'plugin_enable';
    case 'disable':
      return 'plugin_disable';
    case 'uninstall':
      return 'plugin_uninstall';
    case 'upload':
      return 'plugin_install';
    default:
      return null;
  }
}

function requestBodyOf(kind: ActionKind): unknown {
  if (kind === 'uninstall') return { purge_data: false };
  return {};
}

function databaseLabel(driver: PluginDatabaseDriver, t: (key: string) => string): string {
  return driver === 'pgsql' ? t('database.pgsql') : t('database.mysql');
}

function stateColor(state: Plugin['state']): 'green' | 'grey' | 'blue' | 'orange' | 'red' {
  switch (state) {
    case 'enabled':
    case 'installed':
      return 'green';
    case 'disabled':
    case 'uninstalled':
      return 'grey';
    case 'installing':
    case 'upgrading':
    case 'uninstalling':
      return 'blue';
    case 'broken':
      return 'red';
    default:
      return 'orange';
  }
}

function batchDoneCount(operation: NonNullable<ReturnType<typeof usePluginOperation>['operation']>): number {
  if (!operation.items) return 0;
  if (operation.status === 'succeeded') return operation.items.length;
  return operation.items.filter((item) => item.status === 'succeeded').length;
}

/** 插件管理页：市场清单、7 态生命周期、兼容诊断、启停卸载与二次确认。 */
export function PluginsPage() {
  const { t } = useTranslation('plugins');
  const { t: tl } = useTranslation('lifecycle');
  const queryClient = useQueryClient();
  const { data: me } = useMe();
  const isSuper = me?.is_super === true;

  const [tab, setTab] = useState<PluginTab>('all');
  const [keyword, setKeyword] = useState('');
  const [detailCode, setDetailCode] = useState<string | null>(null);
  const [uninstallTarget, setUninstallTarget] = useState<UninstallTarget | null>(null);
  const [requestId, setRequestId] = useState<string | null>(null);
  const [pendingAction, setPendingAction] = useState<PluginAction | null>(null);
  const [submittingAction, setSubmittingAction] = useState<PluginAction | null>(null);
  const [blockedName, setBlockedName] = useState<string | null>(null);
  const [sudoTarget, setSudoTarget] = useState<SudoChallengeTarget | null>(null);
  const [sudoAction, setSudoAction] = useState<PluginAction | null>(null);
  const handledRequest = useRef<string | null>(null);
  const uploadInput = useRef<HTMLInputElement | null>(null);

  const overview = useQuery({
    queryKey: [...PLUGINS_QUERY_KEY, 'overview'],
    queryFn: getPluginsOverview,
    placeholderData: (previous) => previous,
  });
  const market = useQuery({
    queryKey: [...PLUGINS_QUERY_KEY, 'market'],
    queryFn: listMarketPlugins,
  });
  const installed = useQuery({
    queryKey: [...PLUGINS_QUERY_KEY, 'installed'],
    queryFn: listInstalledPlugins,
  });
  const runtime = useQuery({
    queryKey: [...PLUGINS_QUERY_KEY, 'runtime'],
    queryFn: getPluginRuntimeManifest,
    retry: false,
  });
  const operationPoll = usePluginOperation(requestId);
  const operation = operationPoll.operation;

  const refreshPlugins = () => {
    void queryClient.invalidateQueries({ queryKey: PLUGINS_QUERY_KEY });
  };

  const items = useMemo<PluginMarketItem[]>(() => {
    const base =
      market.data?.items ??
      (market.isError
        ? (installed.data?.items ?? []).map((item) => ({
            ...item,
            latest_version: item.version,
            installed: item.state !== 'uninstalled',
            upgrade_available: false,
          }))
        : []);
    return base.map((item) => {
      const runtimeItem = runtime.data?.plugins.find((entry) => entry.app === item.code);
      if (!runtimeItem) return item;
      return {
        ...item,
        version: runtimeItem.version,
        state: runtimeItem.state,
        derived_state: runtimeItem.derived_state,
        state_version: runtimeItem.state_version,
        installed: runtimeItem.state !== 'uninstalled',
      };
    });
  }, [market.data, market.isError, installed.data, runtime.data]);

  const nameOfCode = (code: string): string | null =>
    items.find((item) => item.code === code)?.name ?? null;

  const externalBusyItem = items.find(
    (item) => isRequestRunning(item.task_state) && item.code !== operation?.plugin_code,
  );
  const busyText = operation && isRequestRunning(operation.status) && pendingAction
    ? t('progress.doing', { action: t(`actions.${pendingAction.kind}`), name: pendingAction.name })
    : externalBusyItem
      ? t('progress.busyOther', { name: externalBusyItem.name })
      : null;
  const busy = busyText !== null || submittingAction !== null || sudoTarget !== null;
  const hasExternalBusy = externalBusyItem !== undefined;

  useEffect(() => {
    if (!hasExternalBusy) return;
    const timer = window.setInterval(() => {
      void queryClient.invalidateQueries({ queryKey: PLUGINS_QUERY_KEY });
    }, 3000);
    return () => window.clearInterval(timer);
  }, [hasExternalBusy, queryClient]);

  useEffect(() => {
    if (!operation || isRequestRunning(operation.status)) return;
    if (handledRequest.current === operation.id) return;
    handledRequest.current = operation.id;
    refreshPlugins();
    const action = pendingAction;
    const name = action?.name ?? (operation.plugin_code ? nameOfCode(operation.plugin_code) : null) ?? '';
    if (operation.status === 'succeeded') {
      if (action?.kind === 'upgrade_all') {
        const done = batchDoneCount(operation);
        Toast.success(t('success.batchDone', { count: done }));
      } else if (action?.kind === 'install') Toast.success(t('success.installed', { name }));
      else if (action?.kind === 'enable') Toast.success(t('success.enabled', { name }));
      else if (action?.kind === 'disable') Toast.success(t('success.disabled', { name }));
      else if (action?.kind === 'uninstall') Toast.success(t('success.uninstalled', { name }));
      else Toast.success(t('success.upgraded', { name, version: operation.target_version ?? '' }));
    } else if (operation.status === 'cancelled') {
      Toast.info(t('progress.cancelled'));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [operation?.status, operation?.id]);

  const compiled = overview.data?.compiled === true;
  const opsEnabled = overview.data?.package_ops_enabled === true;
  const canPackageOps = isSuper && opsEnabled && !compiled;
  const canToggle = isSuper && runtime.isSuccess;

  const openSudo = async (action: PluginAction) => {
    const operationName = sudoOperationOf(action.kind);
    if (!operationName) {
      Toast.error(t('operationUnavailable'));
      return;
    }
    let packageSha256: string | null = null;
    let requestBody = requestBodyOf(action.kind);
    if (action.kind === 'upload' && action.file) {
      packageSha256 = await sha256HexBytes(await action.file.arrayBuffer());
      requestBody = { mode: 'install', plugin_code: action.code, package_sha256: packageSha256 };
    }
    setSudoAction(action);
    setSudoTarget({
      operation: operationName,
      pluginCode: action.code,
      pluginName: action.name,
      actionLabel: t(`actions.${action.kind}`),
      targetVersion: action.targetVersion ?? null,
      packageSha256,
      requestBody,
    });
  };

  const handleSubmitError = (error: unknown, action: PluginAction) => {
    if (isAdminApiError(error) && error.code === PLUGIN_ERROR_CODES.SUDO_REQUIRED) {
      void openSudo(action);
      return;
    }
    if (isBusyError(error)) {
      Toast.error(tl('busy'));
      refreshPlugins();
      return;
    }
    if (isPermissionRevoked(error)) {
      showPermissionRevoked(tl);
      return;
    }
    if (
      isAdminApiError(error) &&
      (error.code === PLUGIN_ERROR_CODES.PLUGIN_PACKAGE_INVALID ||
        error.code === PLUGIN_ERROR_CODES.PLUGIN_SIGNATURE_INVALID)
    ) {
      Toast.error(t('uploadInvalid'));
      return;
    }
    Toast.error(adminErrorMessage(error, t('loadFailed')));
  };

  const executeAction = async (action: PluginAction, sudoToken?: string) => {
    setPendingAction(action);
    setSubmittingAction(action);
    try {
      const options = sudoToken ? { sudoToken } : undefined;
      let acceptedId: string;
      if (action.kind === 'install') {
        acceptedId = (await installPlugin(action.code, options)).request_id;
      } else if (action.kind === 'upgrade') {
        acceptedId = (await upgradePlugin(action.code, options)).request_id;
      } else if (action.kind === 'enable') {
        acceptedId = (await enablePlugin(action.code, {}, options)).request_id;
      } else if (action.kind === 'disable') {
        acceptedId = (await disablePlugin(action.code, {}, options)).request_id;
      } else if (action.kind === 'uninstall') {
        acceptedId = (await uninstallPlugin(action.code, options)).request_id;
      } else if (action.kind === 'upgrade_all') {
        acceptedId = (await upgradeAllPlugins(options)).request_id;
      } else if (action.file) {
        acceptedId = (await uploadPluginPackage(action.file, 'install', action.code, options)).request_id;
      } else {
        return;
      }
      handledRequest.current = null;
      setRequestId(acceptedId);
    } catch (error) {
      handleSubmitError(error, action);
    } finally {
      setSubmittingAction(null);
    }
  };

  const startAction = (action: PluginAction) => {
    if (busy) {
      setBlockedName(action.name);
      return;
    }
    void executeAction(action);
  };

  const detail = useQuery({
    queryKey: [...PLUGINS_QUERY_KEY, 'detail', detailCode],
    queryFn: () => getPlugin(detailCode ?? ''),
    enabled: detailCode !== null,
  });
  const detailBase = detail.data ?? null;
  const detailMarket = items.find((item) => item.code === detailCode) ?? null;
  const detailItem: PluginMarketItem | null = detailMarket ?? (detailBase
    ? {
        ...detailBase,
        latest_version: detailBase.version,
        installed: detailBase.state !== 'uninstalled',
        upgrade_available: false,
      }
    : null);

  const upgradeableCount = items.filter((item) => item.installed && item.upgrade_available).length;
  const filtered = useMemo(() => {
    let list = items;
    if (tab === 'installed') list = list.filter((item) => item.installed);
    if (tab === 'upgradeable') list = list.filter((item) => item.installed && item.upgrade_available);
    const search = keyword.trim().toLowerCase();
    if (search) {
      list = list.filter(
        (item) =>
          item.name.toLowerCase().includes(search) ||
          (item.description ?? '').toLowerCase().includes(search),
      );
    }
    return list;
  }, [items, tab, keyword]);

  const isListPending = market.isPending && installed.isPending;
  const isListPaused = market.isPaused || installed.isPaused || overview.isPaused;
  const isListError = (market.isError && installed.isError) || overview.isError;
  const listError = market.error ?? installed.error ?? overview.error;

  const databaseTags = (item: PluginMarketItem) => {
    const compatibility = compatibilityOf(item, overview.data);
    if (!item.databases || item.databases.length === 0) {
      return <Typography.Text type="tertiary" size="small">{t('database.unknown')}</Typography.Text>;
    }
    return (
      <div className="flex flex-wrap items-center gap-1">
        {item.databases.map((driver) => (
          <Tag
            key={driver}
            size="small"
            color={compatibility.hostDriver === driver ? 'green' : 'grey'}
          >
            {databaseLabel(driver, t)}
          </Tag>
        ))}
        {compatibility.status === 'incompatible' ? (
          <Tag size="small" color="red">{t('database.incompatible')}</Tag>
        ) : null}
      </div>
    );
  };

  const stateTags = (item: PluginMarketItem) => (
    <div className="flex flex-wrap justify-end gap-1">
      {isRequestRunning(item.task_state) ? (
        <Tag color="blue" size="small">{t(`requestStates.${item.task_state}`)}</Tag>
      ) : (
        <Tag color={stateColor(item.state)} size="small">{t(`states.${item.state}`)}</Tag>
      )}
      {item.derived_state && item.derived_state !== 'ready' ? (
        <Tag color={item.derived_state === 'draining' ? 'orange' : 'red'} size="small">
          {t(`derivedStates.${item.derived_state}`)}
        </Tag>
      ) : null}
      {item.rolled_back ? <Tag color="orange" size="small">{t('states.rolledBack')}</Tag> : null}
      {item.installed && item.upgrade_available ? (
        <Tag color="blue" size="small">{t('states.upgradeable')}</Tag>
      ) : null}
    </div>
  );

  const diagnostic = (item: PluginMarketItem): { title: string; description: string } | null => {
    if (item.derived_state === 'files_missing') {
      return { title: t('diagnostics.filesMissingTitle'), description: t('diagnostics.filesMissingDesc') };
    }
    if (item.derived_state === 'assembly_mismatch') {
      return { title: t('diagnostics.assemblyMismatchTitle'), description: t('diagnostics.assemblyMismatchDesc') };
    }
    if (item.derived_state === 'recovery_required') {
      return { title: t('diagnostics.recoveryRequiredTitle'), description: t('diagnostics.recoveryRequiredDesc') };
    }
    if (item.state === 'broken') {
      return { title: t('diagnostics.brokenTitle'), description: t('diagnostics.brokenDesc') };
    }
    return null;
  };

  const actionButton = (
    item: PluginMarketItem,
    kind: ActionKind,
    primary: boolean,
    disabled: boolean,
    disabledReason?: string,
  ) => {
    const loading =
      submittingAction?.code === item.code && submittingAction.kind === kind ||
      (operation?.plugin_code === item.code && isRequestRunning(operation.status));
    const button = (
      <Button
        theme={primary ? 'solid' : 'light'}
        size="small"
        loading={loading}
        disabled={disabled || (busy && !loading)}
        onClick={(event) => {
          event.stopPropagation();
          startAction({ kind, code: item.code, name: item.name, targetVersion: item.latest_version });
        }}
      >
        {t(`actions.${kind}`)}
      </Button>
    );
    return disabledReason ? <Tooltip content={disabledReason}>{button}</Tooltip> : button;
  };

  const cardActions = (item: PluginMarketItem) => {
    const compatibility = compatibilityOf(item, overview.data);
    const incompatible = compatibility.status === 'incompatible';
    const incompatibleReason = compatibility.reason ?? t('incompatibleAction');
    const buttons: React.ReactNode[] = [];
    if (item.task_state && isRequestRunning(item.task_state)) {
      buttons.push(
        <Button key="running" size="small" loading disabled>
          {t(`requestStates.${item.task_state}`)}
        </Button>,
      );
      return buttons;
    }
    if (!item.installed || item.state === 'uninstalled') {
      if (canPackageOps) {
        buttons.push(actionButton(item, 'install', true, incompatible, incompatible ? incompatibleReason : undefined));
      }
      return buttons;
    }
    if (pluginNeedsRecovery(item)) {
      return buttons;
    }
    if (item.upgrade_available && canPackageOps) {
      buttons.push(actionButton(item, 'upgrade', true, incompatible, incompatible ? incompatibleReason : undefined));
    }
    if (isPluginEnabled(item)) {
      const url = firstMenuUrl(item.provides);
      if (url && buttons.length === 0) {
        buttons.push(
          <Button key="open" theme="solid" size="small" onClick={(event) => {
            event.stopPropagation();
            window.location.href = url;
          }}>
            {t('actions.open')}
          </Button>,
        );
      }
      buttons.push(actionButton(item, 'disable', false, !canToggle, canToggle ? undefined : t('runtimeDown')));
    } else if (item.state === 'disabled') {
      buttons.push(actionButton(item, 'enable', buttons.length === 0, !canToggle || incompatible, incompatible ? incompatibleReason : canToggle ? undefined : t('runtimeDown')));
    }
    return buttons;
  };

  const card = (item: PluginMarketItem) => {
    const notice = diagnostic(item);
    return (
      <Card key={item.code} style={{ width: 'min(100%, 300px)' }} data-testid={`plugin-card-${item.code}`}>
        <div
          className="flex flex-col gap-3"
          style={{ cursor: 'pointer' }}
          onClick={() => setDetailCode(item.code)}
        >
          <div className="flex items-start justify-between gap-2">
            <Typography.Title heading={6} style={{ margin: 0 }} ellipsis={{ showTooltip: true }}>
              {item.name}
            </Typography.Title>
            {stateTags(item)}
          </div>
          <Typography.Text type="tertiary" size="small" ellipsis={{ rows: 2, showTooltip: true }}>
            {item.description ?? ''}
          </Typography.Text>
          <div>{databaseTags(item)}</div>
          {notice ? (
            <Typography.Text type="danger" size="small">{notice.title}</Typography.Text>
          ) : null}
          <div className="flex items-center justify-between gap-2">
            <Typography.Text type="secondary" size="small">
              {item.installed && item.upgrade_available
                ? t('versionArrow', { from: item.version, to: item.latest_version })
                : item.version}
            </Typography.Text>
            <div className="flex gap-2" onClick={(event) => event.stopPropagation()}>
              {cardActions(item)}
            </div>
          </div>
        </div>
      </Card>
    );
  };

  const progressBanner = operation && isRequestRunning(operation.status) && pendingAction ? (
    <Banner
      type="info"
      fullMode={false}
      closeIcon={null}
      description={[
        t('progress.doing', { action: t(`actions.${pendingAction.kind}`), name: pendingAction.name }),
        operation.progress === null ? null : t('progress.percent', { percent: operation.progress }),
        operation.items ? t('progress.batchSummary', {
          done: batchDoneCount(operation),
          total: operation.items.length,
        }) : null,
        operation.stage_text,
      ].filter((part) => part !== null).join(t('progress.separator'))}
    />
  ) : externalBusyItem ? (
    <Banner
      type="info"
      fullMode={false}
      closeIcon={null}
      description={t('progress.busyOther', { name: externalBusyItem.name })}
    />
  ) : null;

  const failureBanner = operation && operation.status === 'failed' ? (
    <Banner
      type={operation.rolled_back ? 'warning' : 'danger'}
      fullMode={false}
      closeIcon={null}
      title={operation.rolled_back ? t('failed.rolledBackTitle') : t('failed.notRecoveredTitle')}
      description={
        <span className="inline-flex flex-wrap items-center gap-2">
          <span>
            {`${operation.rolled_back ? t('failed.rolledBackDesc') : t('progress.failedTitle')}` +
              `${operation.error_message ? ` ${operation.error_message}` : ''}` +
              `${operation.recovery_required ? ` ${t('diagnostics.recoveryRequiredDesc')}` : ''}`}
          </span>
          {pendingAction ? (
            <Button size="small" onClick={() => startAction(pendingAction)}>
              {t('actions.retry')}
            </Button>
          ) : null}
        </span>
      }
    />
  ) : null;

  const renderDatabaseDetail = (item: PluginMarketItem) => {
    const compatibility = compatibilityOf(item, overview.data);
    return (
      <div className="flex flex-col gap-2">
        <Typography.Text strong>{t('database.title')}</Typography.Text>
        <div>{databaseTags(item)}</div>
        {compatibility.hostDriver ? (
          <Typography.Text type="secondary" size="small">
            {t('database.host', {
              name: databaseLabel(compatibility.hostDriver, t),
              version: compatibility.hostVersion ? ` ${compatibility.hostVersion}` : '',
            })}
          </Typography.Text>
        ) : null}
        {Object.entries(item.database_requirements ?? {}).map(([driver, requirement]) => (
          <Typography.Text key={driver} type="secondary" size="small">
            {t('database.requirement', {
              name: databaseLabel(driver as PluginDatabaseDriver, t),
              version: requirement.min_version,
            })}
          </Typography.Text>
        ))}
        {compatibility.missingExtensions.length > 0 ? (
          <Typography.Text type="danger" size="small">
            {t('database.missingExtensions', { names: compatibility.missingExtensions.join(t('progress.separator')) })}
          </Typography.Text>
        ) : compatibility.status === 'incompatible' && compatibility.reason ? (
          <Typography.Text type="danger" size="small">{compatibility.reason}</Typography.Text>
        ) : null}
      </div>
    );
  };

  const renderDetailActions = (item: PluginMarketItem) => {
    const compatibility = compatibilityOf(item, overview.data);
    const incompatible = compatibility.status === 'incompatible';
    const incompatibleReason = compatibility.reason ?? t('incompatibleAction');
    const canUninstall = canPackageOps && (item.state === 'disabled' || item.state === 'installed') && !pluginHasDiagnostic(item);
    return (
      <div className="flex flex-col gap-3">
        <div className="flex flex-wrap gap-2">
          {item.upgrade_available && canPackageOps ? (
            <span onClick={(event) => event.stopPropagation()}>
              {actionButton(item, 'upgrade', true, incompatible, incompatible ? incompatibleReason : undefined)}
            </span>
          ) : null}
          {isPluginEnabled(item) ? (
            <span onClick={(event) => event.stopPropagation()}>
              {actionButton(item, 'disable', false, !canToggle, canToggle ? undefined : t('runtimeDown'))}
            </span>
          ) : null}
          {item.state === 'disabled' ? (
            <span onClick={(event) => event.stopPropagation()}>
              {actionButton(item, 'enable', true, !canToggle || incompatible, incompatible ? incompatibleReason : canToggle ? undefined : t('runtimeDown'))}
            </span>
          ) : null}
          {item.state !== 'uninstalled' && canPackageOps ? (
            <Tooltip content={canUninstall ? undefined : t('uninstall.mustDisableFirst', { name: item.name })}>
              <Button
                type="danger"
                theme="light"
                disabled={!canUninstall || busy}
                onClick={() => setUninstallTarget({ item })}
              >
                {t('detail.uninstall')}
              </Button>
            </Tooltip>
          ) : null}
        </div>
        {isPluginEnabled(item) && canPackageOps && !canUninstall ? (
          <Typography.Text type="tertiary" size="small">
            {t('uninstall.mustDisableFirst', { name: item.name })}
          </Typography.Text>
        ) : null}
      </div>
    );
  };

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={canPackageOps ? t('subtitle') : t('subtitleReadonly')}
        extra={
          canPackageOps ? (
            <>
              {upgradeableCount > 0 ? (
                <Button
                  theme="light"
                  onClick={() => startAction({
                    kind: 'upgrade_all',
                    code: '*',
                    name: t('batchPlugins'),
                  })}
                  disabled={busy}
                >
                  {t('actions.upgradeAll', { count: upgradeableCount })}
                </Button>
              ) : null}
              <Button icon={<IconUpload />} onClick={() => uploadInput.current?.click()} disabled={busy}>
                {t('actions.upload')}
              </Button>
              <input
                ref={uploadInput}
                type="file"
                accept=".zip"
                hidden
                onChange={(event) => {
                  const file = event.target.files?.[0];
                  event.target.value = '';
                  if (file) {
                    void (async () => {
                      const code = await pluginCodeFromPackage(file);
                      if (code === null) {
                        Toast.error(t('uploadInvalid'));
                        return;
                      }
                      startAction({ kind: 'upload', code, name: file.name, file });
                    })();
                  }
                }}
              />
            </>
          ) : undefined
        }
      />

      {compiled ? <Banner type="info" fullMode={false} description={t('compiledNotice')} closeIcon={null} /> : null}
      {overview.data && !compiled && !opsEnabled ? <Banner type="info" fullMode={false} description={t('opsDisabledNotice')} closeIcon={null} /> : null}
      {runtime.isError ? (
        <Banner
          type="warning"
          fullMode={false}
          description={
            <span className="inline-flex flex-wrap items-center gap-2">
              <span>{`${t('runtimeDown')}${runtime.error instanceof Error ? ` ${runtime.error.message}` : ''}`}</span>
              <Button size="small" onClick={() => void runtime.refetch()}>{t('actions.retry')}</Button>
            </span>
          }
          closeIcon={null}
        />
      ) : null}
      {runtime.data ? (
        <Typography.Text type="tertiary" size="small">
          {t('stateVersion', { version: runtime.data.state_version })}
        </Typography.Text>
      ) : null}
      {market.isError && items.length > 0 ? (
        <Banner type="info" fullMode={false} description={t('marketDown')} closeIcon={null} />
      ) : null}
      {operationPoll.error ? (
        <ErrorState kind="error" error={operationPoll.error} onRetry={operationPoll.retry} showHome={false} />
      ) : null}
      {failureBanner}
      {operation?.status === 'cancelled' ? (
        <Banner type="info" fullMode={false} description={t('progress.cancelled')} closeIcon={null} />
      ) : null}
      {progressBanner}

      <Tabs
        type="line"
        activeKey={tab}
        onChange={(key) => setTab(key as PluginTab)}
        tabBarExtraContent={
          <Input
            prefix={<IconSearch />}
            placeholder={t('searchPlaceholder')}
            value={keyword}
            onChange={setKeyword}
            showClear
            className="w-64 max-w-full"
          />
        }
      >
        <Tabs.TabPane tab={t('tabs.all')} itemKey="all" />
        <Tabs.TabPane tab={t('tabs.installed', { count: items.filter((item) => item.installed).length })} itemKey="installed" />
        <Tabs.TabPane tab={t('tabs.upgradeable', { count: upgradeableCount })} itemKey="upgradeable" />
      </Tabs>

      {isListPaused || isListError ? (
        <Card>
          <ErrorState
            kind="error"
            title={t('loadFailed')}
            error={listError}
            paused={isListPaused}
            onRetry={refreshPlugins}
            showHome={false}
          />
        </Card>
      ) : isListPending ? (
        <div className="flex flex-wrap gap-4">
          {[0, 1, 2].map((index) => (
            <Card key={index} style={{ width: 'min(100%, 300px)' }}>
              <Skeleton placeholder={<Skeleton.Paragraph rows={3} />} loading />
            </Card>
          ))}
        </div>
      ) : filtered.length === 0 ? (
        <Card>
          {keyword ? (
            <Empty title={t('empty.noResult')}>
              <Button size="small" onClick={() => setKeyword('')}>{t('clearSearch')}</Button>
            </Empty>
          ) : canPackageOps ? (
            <Empty title={t('empty.installed')} description={t('empty.installedDesc')}>
              <Button size="small" theme="solid" onClick={() => setTab('all')}>{t('empty.goMarket')}</Button>
            </Empty>
          ) : (
            <Empty
              image={<IllustrationNoAccess />}
              title={t('empty.installed')}
              description={t('empty.installedReadonlyDesc')}
            />
          )}
        </Card>
      ) : (
        <div className="flex flex-wrap gap-4">{filtered.map(card)}</div>
      )}

      <SideSheet
        visible={detailCode !== null}
        title={t('detail.title')}
        width={440}
        onCancel={() => setDetailCode(null)}
      >
        {detail.isPending && !detailItem ? (
          <Skeleton placeholder={<Skeleton.Paragraph rows={4} />} loading />
        ) : detail.isError && !detailItem ? (
          <ErrorState kind="error" error={detail.error} onRetry={() => void detail.refetch()} showHome={false} />
        ) : detailItem ? (
          <div className="flex flex-col gap-4">
            <div className="flex items-start justify-between gap-2">
              <div>
                <Typography.Title heading={5} style={{ margin: 0 }}>{detailItem.name}</Typography.Title>
                <Typography.Text type="secondary" size="small">
                  {t('detail.version')} {detailItem.version}
                  {detailItem.upgrade_available ? `（${t('detail.latestVersion', { version: detailItem.latest_version })}）` : ''}
                </Typography.Text>
              </div>
              {stateTags(detailItem)}
            </div>
            {detailItem.description ? <Typography.Paragraph>{detailItem.description}</Typography.Paragraph> : null}
            {renderDatabaseDetail(detailItem)}
            <div className="flex flex-col gap-1">
              <Typography.Text strong>{t('dependencies.title')}</Typography.Text>
              <Typography.Text type="secondary" size="small">
                {requiredDependencies(detailItem).join('、') || t('dependencies.none')}
              </Typography.Text>
              {optionalDependencies(detailItem).length > 0 ? (
                <Typography.Text type="secondary" size="small">
                  {t('dependencies.optional')}：{optionalDependencies(detailItem).join('、')}
                </Typography.Text>
              ) : null}
            </div>
            {diagnostic(detailItem) ? (
              <Banner
                type="warning"
                fullMode={false}
                closeIcon={null}
                title={diagnostic(detailItem)?.title}
                description={diagnostic(detailItem)?.description}
              />
            ) : null}
            {compiled ? (
              <Banner
                type="info"
                fullMode={false}
                closeIcon={null}
                title={t('diagnostics.readonlyTitle')}
                description={t('diagnostics.readonlyDesc')}
              />
            ) : null}
            <div className="flex flex-col gap-1">
              <Typography.Text strong>{t('detail.runtimeTitle')}</Typography.Text>
              <Typography.Text type="secondary" size="small">
                {detailItem.install_time ? t('detail.installTime', { time: detailItem.install_time }) : t(`states.${detailItem.state}`)}
              </Typography.Text>
              <Typography.Text type={detailItem.signature_verified ? 'secondary' : 'danger'} size="small">
                {detailItem.signature_verified ? t('detail.signatureOk') : t('detail.signatureMissing')}
              </Typography.Text>
            </div>
            {menuNames(detailItem.provides).length > 0 ? (
              <div>
                <Typography.Text strong>{t('detail.provides')}</Typography.Text>
                <Typography.Text type="secondary">{menuNames(detailItem.provides).join('、')}</Typography.Text>
              </div>
            ) : null}
            {renderDetailActions(detailItem)}
          </div>
        ) : null}
      </SideSheet>

      <Modal
        visible={uninstallTarget !== null}
        title={t('uninstall.title', { name: uninstallTarget?.item.name ?? '' })}
        okText={t('uninstall.confirm')}
        cancelText={t('uninstall.cancel')}
        okType="danger"
        confirmLoading={submittingAction?.kind === 'uninstall'}
        onOk={() => {
          if (uninstallTarget) {
            const item = uninstallTarget.item;
            setUninstallTarget(null);
            startAction({ kind: 'uninstall', code: item.code, name: item.name });
          }
        }}
        onCancel={() => setUninstallTarget(null)}
      >
        <div className="flex flex-col gap-3">
          <Typography.Paragraph style={{ margin: 0 }}>
            {t('uninstall.content', { name: uninstallTarget?.item.name ?? '' })}
          </Typography.Paragraph>
          <Banner
            type="info"
            fullMode={false}
            closeIcon={null}
            title={t('uninstall.retentionTitle')}
            description={t('uninstall.retentionDesc')}
          />
        </div>
      </Modal>

      <Modal
        visible={blockedName !== null}
        title={t('uninstall.blockedTitle', { name: blockedName ?? '' })}
        okText={t('uninstall.blockedOk')}
        hasCancel={false}
        onOk={() => setBlockedName(null)}
        onCancel={() => setBlockedName(null)}
      >
        <Typography.Paragraph style={{ margin: 0 }}>
          {busyText ?? tl('busy')}
        </Typography.Paragraph>
      </Modal>

      <SudoConfirmModal
        key={sudoTarget ? `${sudoTarget.operation}:${sudoTarget.pluginCode}` : 'sudo-closed'}
        visible={sudoTarget !== null}
        target={sudoTarget}
        onCancel={() => {
          setSudoTarget(null);
          setSudoAction(null);
        }}
        onVerified={(sudoToken) => {
          const action = sudoAction;
          setSudoTarget(null);
          setSudoAction(null);
          if (action) void executeAction(action, sudoToken);
        }}
      />
    </div>
  );
}
