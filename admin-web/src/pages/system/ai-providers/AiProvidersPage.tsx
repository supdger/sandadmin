import { useMemo, useState } from 'react';

import {
  Banner,
  Button,
  Card,
  Space,
  Table,
  Tag,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { IconPlus, IconRefresh } from '@douyinfe/semi-icons';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  deleteAiProvider,
  listAiProviders,
  testAiProvider,
  writeAiProviderState,
  type AiProvider,
  type AiProbeResult,
} from '@/api/v1/aiProviders';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { confirmAction, confirmDanger } from '@/lib/confirmAction';
import { adminErrorMessage } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { AiProviderFormModal } from './AiProviderFormModal';

const AI_PROVIDERS_QUERY_KEY = ['v1', 'aiProviders'] as const;

function formatDriverLabel(driver: AiProvider['driver'], t: (key: string) => string): string {
  return t(`drivers.${driver}`);
}

function formatProviderKeyText(
  provider: AiProvider,
  t: (key: string, options?: Record<string, unknown>) => string,
): string {
  return provider.has_key ? t('table.keyMasked', { last4: provider.key_last4 }) : t('table.keyMissing');
}

function formatSettingsText(
  provider: AiProvider,
  t: (key: string, options?: Record<string, unknown>) => string,
): string {
  const maxTokens = provider.max_tokens ? String(provider.max_tokens) : t('settings.default');
  const timeout = provider.timeout_ms ? t('settings.timeoutSeconds', { count: Math.round(provider.timeout_ms / 1000) }) : t('settings.default');
  return t('settings.value', { maxTokens, timeout });
}

function resolveProbe(provider: AiProvider, local: AiProbeResult | undefined): {
  ok: boolean | null;
  latency: number | null;
  message: string;
  time: string | null;
} {
  if (local) {
    return {
      ok: local.ok,
      latency: local.latency_ms,
      message: local.message,
      time: null,
    };
  }
  if (typeof provider.last_probe_ok === 'boolean') {
    return {
      ok: provider.last_probe_ok,
      latency: provider.last_probe_latency_ms ?? null,
      message: provider.last_probe_message ?? '',
      time: provider.last_probe_time ?? null,
    };
  }
  return { ok: null, latency: null, message: '', time: null };
}

/** SandAI 模型供应商配置页：列表、启停、默认项、删除与连通性探测。 */
export function AiProvidersPage() {
  const { t } = useTranslation('aiProviders');
  const queryClient = useQueryClient();

  const canCreate = useCan('ai:provider:create');
  const canUpdate = useCan('ai:provider:update');
  const canDelete = useCan('ai:provider:delete');
  const canTest = useCan('ai:provider:test');

  const [formState, setFormState] = useState<{ open: boolean; provider: AiProvider | null }>({
    open: false,
    provider: null,
  });
  const [probeResults, setProbeResults] = useState<Record<string, AiProbeResult>>({});
  const [testingId, setTestingId] = useState<string | null>(null);

  const listQuery = useQuery({
    queryKey: AI_PROVIDERS_QUERY_KEY,
    queryFn: listAiProviders,
  });
  const providers = useMemo(() => listQuery.data ?? [], [listQuery.data]);
  const enabledProviders = providers.filter((provider) => provider.status === 1);
  const defaultProvider =
    providers.find((provider) => provider.is_default === true) ?? enabledProviders[0] ?? null;
  const testedCount = providers.filter(
    (provider) => typeof provider.last_probe_ok === 'boolean' || probeResults[provider.id] !== undefined,
  ).length;

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: AI_PROVIDERS_QUERY_KEY });
  };

  const showError = (error: unknown, fallback: string) => {
    Toast.error(adminErrorMessage(error, fallback));
  };

  const runTest = async (provider: AiProvider) => {
    if (testingId) {
      return;
    }
    setTestingId(provider.id);
    try {
      const result = await testAiProvider(provider.id);
      setProbeResults((current) => ({ ...current, [provider.id]: result }));
      if (result.ok) {
        Toast.success(t('probe.success', { latency: result.latency_ms }));
      } else {
        Toast.warning(t('probe.failed', { message: result.message, latency: result.latency_ms }));
      }
    } catch (error) {
      showError(error, t('probe.failedGeneric'));
    } finally {
      setTestingId(null);
    }
  };

  const toggleStatus = (provider: AiProvider) => {
    const disabling = provider.status === 1;
    const confirm = disabling ? confirmDanger : confirmAction;
    confirm({
      title: t(disabling ? 'confirm.disableTitle' : 'confirm.enableTitle', { name: provider.name }),
      content: t(disabling ? 'confirm.disableContent' : 'confirm.enableContent'),
      okText: disabling ? t('actions.disable') : t('actions.enable'),
      cancelText: t('actions.thinkAgain'),
      okType: disabling ? 'danger' : 'primary',
      onOk: async () => {
        try {
          await writeAiProviderState(provider, { status: disabling ? 2 : 1 });
          Toast.success(t(disabling ? 'toast.disabled' : 'toast.enabled', { name: provider.name }));
          refresh();
        } catch (error) {
          showError(error, t('toast.saveFailed'));
        }
      },
    });
  };

  const makeDefault = (provider: AiProvider) => {
    confirmAction({
      title: t('confirm.defaultTitle', { name: provider.name }),
      content: t('confirm.defaultContent', { model: provider.model }),
      okText: t('actions.setDefault'),
      cancelText: t('actions.thinkAgain'),
      onOk: async () => {
        try {
          await writeAiProviderState(provider, { is_default: true });
          Toast.success(t('toast.defaultSaved', { name: provider.name }));
          refresh();
        } catch (error) {
          showError(error, t('toast.saveFailed'));
        }
      },
    });
  };

  const removeProvider = (provider: AiProvider) => {
    confirmDanger({
      title: t('confirm.deleteTitle', { name: provider.name }),
      content: t('confirm.deleteContent'),
      okText: t('actions.delete'),
      cancelText: t('actions.thinkAgain'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteAiProvider(provider.id);
          Toast.success(t('toast.deleted', { name: provider.name }));
          refresh();
        } catch (error) {
          showError(error, t('toast.deleteFailed'));
        }
      },
    });
  };

  const columns: ColumnProps<AiProvider>[] = [
    {
      title: t('table.name'),
      dataIndex: 'name',
      render: (_value, provider) => (
        <span className="flex items-center gap-2">
          <Typography.Text strong ellipsis={{ showTooltip: true }}>{provider.name}</Typography.Text>
          {provider.is_default === true || defaultProvider?.id === provider.id ? (
            <Tag color="blue" size="small">{t('table.default')}</Tag>
          ) : null}
        </span>
      ),
    },
    {
      title: t('table.driver'),
      dataIndex: 'driver',
      width: 150,
      render: (_value, provider) => formatDriverLabel(provider.driver, t),
    },
    {
      title: t('table.endpoint'),
      dataIndex: 'endpoint',
      width: 240,
      render: (_value, provider) => (
        <Typography.Text ellipsis={{ showTooltip: true }} style={{ maxWidth: 220 }}>
          {provider.endpoint}
        </Typography.Text>
      ),
    },
    {
      title: t('table.model'),
      dataIndex: 'model',
      width: 170,
      render: (_value, provider) => <Typography.Text code>{provider.model}</Typography.Text>,
    },
    {
      title: t('table.apiKey'),
      width: 120,
      render: (_value, provider) => (
        <Typography.Text type={provider.has_key ? undefined : 'danger'}>
          {formatProviderKeyText(provider, t)}
        </Typography.Text>
      ),
    },
    {
      title: t('table.settings'),
      width: 180,
      render: (_value, provider) => formatSettingsText(provider, t),
    },
    {
      title: t('table.status'),
      width: 90,
      render: (_value, provider) => (
        <Tag color={provider.status === 1 ? 'green' : 'grey'} size="small">
          {provider.status === 1 ? t('status.enabled') : t('status.disabled')}
        </Tag>
      ),
    },
    {
      title: t('table.probe'),
      width: 170,
      render: (_value, provider) => {
        const probe = resolveProbe(provider, probeResults[provider.id]);
        if (probe.ok === null) {
          return <Typography.Text type="tertiary">{t('probe.none')}</Typography.Text>;
        }
        return (
          <span className="flex flex-col">
            <Typography.Text type={probe.ok ? 'success' : 'danger'}>
              {probe.ok ? t('probe.ok') : probe.message || t('probe.bad')}
            </Typography.Text>
            <Typography.Text type="tertiary" size="small">
              {probe.latency === null ? '' : t('probe.latency', { latency: probe.latency })}
              {probe.time ? ` · ${formatDateTime(probe.time)}` : ''}
            </Typography.Text>
          </span>
        );
      },
    },
    {
      title: t('table.actions'),
      width: 330,
      fixed: 'right',
      render: (_value, provider) => (
        <Space spacing={4}>
          {canTest ? (
            <Button
              size="small"
              theme="borderless"
              loading={testingId === provider.id}
              disabled={testingId !== null && testingId !== provider.id}
              onClick={() => void runTest(provider)}
            >
              {t('actions.test')}
            </Button>
          ) : null}
          {canUpdate ? (
            <Button size="small" theme="borderless" onClick={() => setFormState({ open: true, provider })}>
              {t('actions.edit')}
            </Button>
          ) : null}
          {canUpdate && provider.is_default !== true ? (
            <Button size="small" theme="borderless" onClick={() => makeDefault(provider)}>
              {t('actions.setDefault')}
            </Button>
          ) : null}
          {canUpdate ? (
            <Button size="small" theme="borderless" onClick={() => toggleStatus(provider)}>
              {provider.status === 1 ? t('actions.disable') : t('actions.enable')}
            </Button>
          ) : null}
          {canDelete ? (
            <Button size="small" theme="borderless" type="danger" onClick={() => removeProvider(provider)}>
              {t('actions.delete')}
            </Button>
          ) : null}
        </Space>
      ),
    },
  ];

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('title')}
        subtitle={t('subtitle')}
        extra={
          <>
            <Button icon={<IconRefresh />} loading={listQuery.isFetching} onClick={refresh}>
              {t('actions.refresh')}
            </Button>
            {canCreate ? (
              <Button
                type="primary"
                icon={<IconPlus />}
                onClick={() => setFormState({ open: true, provider: null })}
              >
                {t('actions.add')}
              </Button>
            ) : null}
          </>
        }
      />

      {enabledProviders.length === 0 && !listQuery.isPending ? (
        <Banner
          type="warning"
          fullMode={false}
          closeIcon={null}
          description={
            <span className="inline-flex flex-wrap items-center gap-3">
              {t('emptyEnabled.notice')}
              {canCreate ? (
                <Button size="small" onClick={() => setFormState({ open: true, provider: null })}>
                  {t('emptyEnabled.action')}
                </Button>
              ) : null}
            </span>
          }
        />
      ) : null}

      <div className="grid grid-cols-1 gap-4 md:grid-cols-3">
        <Card title={t('summary.defaultModel')}>
          <Typography.Title heading={5} style={{ margin: 0 }}>
            {defaultProvider?.model ?? t('summary.none')}
          </Typography.Title>
          <Typography.Text type="tertiary" size="small">
            {defaultProvider ? defaultProvider.name : t('summary.noneHint')}
          </Typography.Text>
        </Card>
        <Card title={t('summary.available')}>
          <Typography.Title heading={5} style={{ margin: 0 }}>
            {t('summary.availableCount', { enabled: enabledProviders.length, total: providers.length })}
          </Typography.Title>
          <Typography.Text type="tertiary" size="small">{t('summary.availableHint')}</Typography.Text>
        </Card>
        <Card title={t('summary.probe')}>
          <Typography.Title heading={5} style={{ margin: 0 }}>
            {testedCount > 0 ? t('summary.probeTested', { count: testedCount }) : t('probe.none')}
          </Typography.Title>
          <Typography.Text type="tertiary" size="small">{t('summary.probeHint')}</Typography.Text>
        </Card>
      </div>

      {listQuery.isPending ? (
        <Table columns={columns} dataSource={[]} loading pagination={false} />
      ) : listQuery.isError && providers.length === 0 ? (
        <ErrorState kind="error" error={listQuery.error} onRetry={refresh} showHome={false} />
      ) : (
        <Table
          columns={columns}
          dataSource={providers}
          rowKey="id"
          pagination={false}
          empty={
            <Empty title={t('empty.title')} description={t('empty.description')}>
              {canCreate ? (
                <Button type="primary" onClick={() => setFormState({ open: true, provider: null })}>
                  {t('actions.addFirst')}
                </Button>
              ) : null}
            </Empty>
          }
        />
      )}

      <AiProviderFormModal
        visible={formState.open}
        provider={formState.provider}
        onClose={() => setFormState({ open: false, provider: null })}
        onSaved={refresh}
      />
    </div>
  );
}
