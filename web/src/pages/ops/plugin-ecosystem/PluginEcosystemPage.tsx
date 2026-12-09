import { useState } from 'react';

import { Button, Card, Pagination, Table, Tabs, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { IconRefresh } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { opsApi, type PluginDependencyRow, type PluginEcosystemItem } from '@/api/v1/ops';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { formatDateTime } from '@/lib/format';

const PAGE_SIZE = 20;

function stateColor(state: PluginEcosystemItem['state']): 'green' | 'blue' | 'red' | 'grey' | 'orange' {
  if (state === 'enabled') return 'green';
  if (state === 'upgrading') return 'blue';
  if (state === 'failed') return 'red';
  if (state === 'installed') return 'orange';
  return 'grey';
}

function dependencyText(value: unknown): string {
  if (!value || typeof value !== 'object' || Array.isArray(value)) return '';
  const entries = Object.entries(value as Record<string, unknown>);
  return entries.map(([key, item]) => `${key} ${String(item)}`).join('，');
}

/** 插件生态治理：已安装清单、依赖矩阵、启停与生命周期状态。 */
export function PluginEcosystemPage() {
  const { t } = useTranslation('ops');
  const queryClient = useQueryClient();
  const canEnable = useCan('ops:plugin-ecosystem:enable');
  const canDisable = useCan('ops:plugin-ecosystem:disable');
  const [tab, setTab] = useState('installed');
  const [installedPage, setInstalledPage] = useState(1);

  const installedQuery = useQuery({
    queryKey: ['ops', 'plugin-ecosystem', installedPage],
    queryFn: () => opsApi.listPluginEcosystem({ page: installedPage, page_size: PAGE_SIZE }),
    refetchInterval: (query) =>
      (query.state.data?.items ?? []).some((item) => item.state === 'upgrading') ? 3_000 : false,
  });
  const matrixQuery = useQuery({
    queryKey: ['ops', 'plugin-dependency-matrix'],
    queryFn: opsApi.dependencyMatrix,
    enabled: tab === 'matrix',
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['ops', 'plugin-ecosystem'] });
    void queryClient.invalidateQueries({ queryKey: ['ops', 'plugin-dependency-matrix'] });
  };

  const enable = useMutation({
    mutationFn: (code: string) => opsApi.enablePlugin(code),
    onSuccess: () => {
      Toast.success(t('plugins.success.enabled'));
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('plugins.errors.submitFailed'))),
  });
  const disable = useMutation({
    mutationFn: (code: string) => opsApi.disablePlugin(code),
    onSuccess: () => {
      Toast.success(t('plugins.success.disabled'));
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('plugins.errors.submitFailed'))),
  });

  const confirmDisable = (item: PluginEcosystemItem) => {
    confirmDanger({
      title: t('plugins.disableConfirmTitle', { name: item.name }),
      content: t('plugins.disableConfirmContent'),
      okText: t('plugins.disable'),
      cancelText: t('transfer.cancel'),
      onOk: () => disable.mutate(item.code),
    });
  };

  const installedColumns: ColumnProps<PluginEcosystemItem>[] = [
    {
      title: t('plugins.columns.name'),
      dataIndex: 'name',
      render: (_value, item) => (
        <span>
          <Typography.Text strong>{item.name}</Typography.Text>{' '}
          <Typography.Text code size="small">{item.code}</Typography.Text>
        </span>
      ),
    },
    { title: t('plugins.columns.version'), dataIndex: 'version' },
    {
      title: t('plugins.columns.state'),
      dataIndex: 'state',
      render: (value, item) => <Tag color={stateColor(item.state)}>{t(`plugins.states.${String(value ?? '')}`)}</Tag>,
    },
    {
      title: t('plugins.columns.dependencies'),
      dataIndex: 'dependencies',
      render: (value) => dependencyText(value) || t('plugins.emptyDependencies'),
    },
    {
      title: t('plugins.columns.dependents'),
      dataIndex: 'dependents',
      render: (value) => (Array.isArray(value) && value.length ? value.join('，') : '—'),
    },
    {
      title: t('plugins.columns.message'),
      dataIndex: 'lifecycle_message',
      render: (value) => (
        <Typography.Text type={value ? 'warning' : 'tertiary'} ellipsis={{ rows: 1, showTooltip: true }}>
          {value ? String(value) : '—'}
        </Typography.Text>
      ),
    },
    {
      title: t('plugins.columns.updateTime'),
      dataIndex: 'update_time',
      render: (value) => (value ? formatDateTime(String(value)) : '—'),
    },
    {
      title: t('plugins.columns.actions'),
      dataIndex: 'actions',
      render: (_value, item) =>
        item.state === 'enabled' ? (
          <Button
            size="small"
            theme="borderless"
            type="warning"
            disabled={!canDisable}
            loading={disable.isPending && disable.variables === item.code}
            onClick={() => confirmDisable(item)}
          >
            {t('plugins.disable')}
          </Button>
        ) : (
          <Button
            size="small"
            theme="borderless"
            disabled={!canEnable || item.state === 'upgrading'}
            loading={enable.isPending && enable.variables === item.code}
            onClick={() => enable.mutate(item.code)}
          >
            {t('plugins.enable')}
          </Button>
        ),
    },
  ];

  const matrixColumns: ColumnProps<PluginDependencyRow>[] = [
    { title: t('plugins.columns.name'), dataIndex: 'code', render: (value) => <Typography.Text code>{String(value ?? '')}</Typography.Text> },
    { title: t('plugins.columns.requiresHost'), dataIndex: 'requires_host' },
    { title: t('plugins.columns.requiresPhp'), dataIndex: 'requires_php' },
    {
      title: t('plugins.columns.dependencies'),
      dataIndex: 'dependencies',
      render: (value) => dependencyText(value) || t('plugins.emptyDependencies'),
    },
    {
      title: t('plugins.columns.compatible'),
      dataIndex: 'compatible',
      render: (value) => (
        <Tag color={value === true ? 'green' : 'red'}>
          {value === true ? t('plugins.compatible.yes') : t('plugins.compatible.no')}
        </Tag>
      ),
    },
    {
      title: t('plugins.columns.problems'),
      dataIndex: 'problems',
      render: (value) => (Array.isArray(value) && value.length ? value.map((item) => <Tag key={String(item)} color="orange">{String(item)}</Tag>) : '—'),
    },
  ];

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('plugins.title')}
        subtitle={t('plugins.subtitle')}
        extra={<Button icon={<IconRefresh />} onClick={refresh}>{t('taskCenter.refresh')}</Button>}
      />

      <Tabs activeKey={tab} onChange={setTab} type="line">
        <Tabs.TabPane tab={t('plugins.installedList')} itemKey="installed" />
        <Tabs.TabPane tab={t('plugins.dependencyMatrix')} itemKey="matrix" />
      </Tabs>

      {tab === 'installed' ? (
        installedQuery.isError ? (
          <ErrorState kind="error" error={installedQuery.error} onRetry={refresh} showHome={false} title={t('plugins.errors.loadFailed')} />
        ) : (
          <Card>
            <Table
              columns={installedColumns}
              dataSource={installedQuery.data?.items ?? []}
              rowKey="code"
              loading={installedQuery.isPending}
              pagination={false}
              empty={<Empty title={t('plugins.installedList')} />}
            />
            {(installedQuery.data?.total ?? 0) > PAGE_SIZE ? (
              <div className="mt-3 flex justify-end">
                <Pagination currentPage={installedPage} pageSize={PAGE_SIZE} total={installedQuery.data?.total ?? 0} showTotal onPageChange={setInstalledPage} />
              </div>
            ) : null}
          </Card>
        )
      ) : (
        <Card>
          <Table
            columns={matrixColumns}
            dataSource={matrixQuery.data?.items ?? []}
            rowKey="code"
            loading={matrixQuery.isPending}
            pagination={false}
            empty={<Empty title={t('plugins.dependencyMatrix')} />}
          />
        </Card>
      )}
    </div>
  );
}
