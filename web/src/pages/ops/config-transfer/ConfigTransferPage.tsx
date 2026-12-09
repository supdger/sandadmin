import { useRef, useState } from 'react';

import {
  Button,
  Card,
  Input,
  Pagination,
  Select,
  Table,
  Tag,
  TextArea,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { IconDownload, IconUpload } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import {
  opsApi,
  type ImportDiffItem,
  type ImportPrecheck,
  type TransferTask,
  type TransferKind,
} from '@/api/v1/ops';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { saveDownloadedFile } from '@/pages/org/shared/download';

const PAGE_SIZE = 20;

function lines(value: string): string[] {
  return value
    .split('\n')
    .map((item) => item.trim())
    .filter(Boolean);
}

function valueText(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'string') return value;
  return JSON.stringify(value);
}

function stateColor(state: TransferTask['state']): 'green' | 'blue' | 'red' | 'grey' | 'orange' {
  if (state === 'succeeded') return 'green';
  if (state === 'running') return 'blue';
  if (state === 'failed') return 'red';
  if (state === 'queued') return 'orange';
  return 'grey';
}

/** 配置与字典导入导出：导出筛选、导入预检差异预览、确认提交。 */
export function ConfigTransferPage() {
  const { t } = useTranslation('ops');
  const queryClient = useQueryClient();
  const canExport = useCan('ops:config-transfer:export');
  const canImport = useCan('ops:config-transfer:import');

  const [kind, setKind] = useState<TransferKind>('all');
  const [configKeys, setConfigKeys] = useState('');
  const [dictTypes, setDictTypes] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [precheck, setPrecheck] = useState<ImportPrecheck | null>(null);
  const [exportPage, setExportPage] = useState(1);
  const fileInput = useRef<HTMLInputElement | null>(null);

  const exportsQuery = useQuery({
    queryKey: ['ops', 'config-transfers', 'exports', exportPage],
    queryFn: () => opsApi.listExports({ page: exportPage, page_size: PAGE_SIZE }),
    refetchInterval: (query) =>
      (query.state.data?.items ?? []).some((item) => item.state === 'queued' || item.state === 'running') ? 3_000 : false,
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['ops', 'config-transfers'] });
  };

  const createExport = useMutation({
    mutationFn: () =>
      opsApi.createExport({
        kind,
        config_keys: kind === 'dictionary' ? undefined : lines(configKeys),
        dict_types: kind === 'config' ? undefined : lines(dictTypes),
      }),
    onSuccess: () => {
      Toast.success(t('transfer.exportCreated'));
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('transfer.errors.exportFailed'))),
  });

  const runPrecheck = useMutation({
    mutationFn: (nextFile: File) => opsApi.precheckImport(nextFile),
    onSuccess: (result, nextFile) => {
      if (nextFile !== file) {
        return;
      }
      setPrecheck(result);
      Toast.success(t('transfer.precheckReady'));
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('transfer.errors.precheckFailed'))),
  });

  const confirmImport = useMutation({
    mutationFn: (batchId: string) => opsApi.confirmImport(batchId),
    onSuccess: () => {
      Toast.success(t('transfer.importAccepted'));
      setPrecheck(null);
      setFile(null);
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('transfer.errors.confirmFailed'))),
  });

  const download = async (task: TransferTask) => {
    try {
      const result = await opsApi.downloadExport(task.id);
      saveDownloadedFile(result, task.file_name ?? `${task.id}.json`);
      Toast.success(t('transfer.downloaded'));
    } catch (error) {
      Toast.error(adminErrorMessage(error, t('transfer.errors.exportFailed')));
    }
  };

  const exportColumns: ColumnProps<TransferTask>[] = [
    {
      title: t('transfer.columns.fileName'),
      dataIndex: 'file_name',
      render: (value, item) => valueText(value ?? item.id),
    },
    {
      title: t('transfer.columns.kind'),
      dataIndex: 'kind',
      render: (value) => t(`transfer.kinds.${String(value ?? 'all')}`),
    },
    {
      title: t('transfer.columns.state'),
      dataIndex: 'state',
      render: (value, item) => <Tag color={stateColor(item.state)}>{t(`transfer.states.${String(value ?? '')}`)}</Tag>,
    },
    {
      title: t('transfer.columns.createTime'),
      dataIndex: 'create_time',
      render: (value) => formatDateTime(String(value ?? '')),
    },
    {
      title: t('transfer.columns.finishTime'),
      dataIndex: 'finish_time',
      render: (value) => (value ? formatDateTime(String(value)) : '—'),
    },
    {
      title: t('transfer.columns.actions'),
      dataIndex: 'actions',
      render: (_value, item) =>
        item.state === 'succeeded' && canExport ? (
          <Button size="small" theme="borderless" icon={<IconDownload />} onClick={() => void download(item)}>
            {t('transfer.download')}
          </Button>
        ) : (
          '—'
        ),
    },
  ];

  const diffColumns: ColumnProps<ImportDiffItem>[] = [
    {
      title: t('transfer.columns.targetType'),
      dataIndex: 'target_type',
      render: (value) => (String(value) === 'config' ? t('transfer.kinds.config') : t('transfer.kinds.dictionary')),
    },
    { title: t('transfer.columns.targetKey'), dataIndex: 'target_key' },
    {
      title: t('transfer.columns.changeType'),
      dataIndex: 'change_type',
      render: (value) => {
        const key = String(value ?? 'unchanged');
        return <Tag color={key === 'delete' ? 'red' : key === 'create' ? 'green' : key === 'update' ? 'blue' : 'grey'}>{t(`transfer.changes.${key}`)}</Tag>;
      },
    },
    {
      title: t('transfer.columns.before'),
      dataIndex: 'before',
      render: (value) => <Typography.Text ellipsis={{ rows: 2, showTooltip: true }}>{valueText(value)}</Typography.Text>,
    },
    {
      title: t('transfer.columns.after'),
      dataIndex: 'after',
      render: (value) => <Typography.Text ellipsis={{ rows: 2, showTooltip: true }}>{valueText(value)}</Typography.Text>,
    },
    {
      title: t('transfer.columns.issues'),
      dataIndex: 'issues',
      render: (value) => {
        const issues = Array.isArray(value) ? (value as ImportDiffItem['issues']) : [];
        if (issues.length === 0) return '—';
        return issues.map((issue, index) => (
          <Tag key={`${issue.line_no ?? 0}-${index}`} color={issue.level === 'error' ? 'red' : 'orange'}>
            {issue.message}
          </Tag>
        ));
      },
    },
  ];

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('transfer.title')} subtitle={t('transfer.subtitle')} />

      <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
        <Card title={t('transfer.exportTitle')}>
          <div className="flex flex-col gap-3">
            <Select
              value={kind}
              optionList={(['all', 'config', 'dictionary'] as TransferKind[]).map((value) => ({
                label: t(`transfer.kinds.${value}`),
                value,
              }))}
              onChange={(value) => setKind(String(value) as TransferKind)}
              style={{ width: 220 }}
              aria-label={t('transfer.kind')}
            />
            <TextArea
              value={configKeys}
              onChange={setConfigKeys}
              rows={3}
              placeholder={t('transfer.configKeys')}
              disabled={kind === 'dictionary'}
            />
            <TextArea
              value={dictTypes}
              onChange={setDictTypes}
              rows={3}
              placeholder={t('transfer.dictTypes')}
              disabled={kind === 'config'}
            />
            <div>
              <Button
                theme="solid"
                loading={createExport.isPending}
                disabled={!canExport}
                onClick={() => createExport.mutate()}
              >
                {t('transfer.createExport')}
              </Button>
            </div>
          </div>
        </Card>

        <Card title={t('transfer.importTitle')}>
          <div className="flex flex-col gap-3">
            <Input value={file?.name ?? ''} placeholder={t('transfer.file')} readonly />
            <input
              ref={fileInput}
              type="file"
              accept=".json,.csv"
              hidden
              onChange={(event) => {
                const next = event.target.files?.[0] ?? null;
                event.target.value = '';
                setFile(next);
                setPrecheck(null);
              }}
            />
            <div className="flex gap-2">
              <Button disabled={!canImport} onClick={() => fileInput.current?.click()}>
                {t('transfer.file')}
              </Button>
              <Button
                icon={<IconUpload />}
                theme="solid"
                disabled={!file || !canImport}
                loading={runPrecheck.isPending}
                onClick={() => file && runPrecheck.mutate(file)}
              >
                {t('transfer.precheck')}
              </Button>
              {precheck ? (
                <Button
                  theme="solid"
                  type="warning"
                  loading={confirmImport.isPending}
                  onClick={() => confirmImport.mutate(precheck.batch_id)}
                >
                  {t('transfer.confirmImport')}
                </Button>
              ) : null}
            </div>
            {precheck ? (
              <Typography.Text type="secondary">
                {t('transfer.precheckSummary', { rows: precheck.row_count, changes: precheck.change_count, issues: precheck.issue_count })}
              </Typography.Text>
            ) : null}
          </div>
        </Card>
      </div>

      {precheck ? (
        <Card title={`${t('transfer.importTitle')}：${precheck.file_name}`}>
          <Table
            columns={diffColumns}
            dataSource={precheck.items}
            rowKey="id"
            pagination={false}
            empty={<Empty title={t('transfer.diffEmpty')} />}
          />
        </Card>
      ) : null}

      <Card title={t('transfer.exportTitle')}>
        {exportsQuery.isError ? (
          <ErrorState kind="error" error={exportsQuery.error} onRetry={refresh} showHome={false} title={t('transfer.errors.loadFailed')} />
        ) : (
          <>
            <Table
              columns={exportColumns}
              dataSource={exportsQuery.data?.items ?? []}
              rowKey="id"
              loading={exportsQuery.isPending}
              pagination={false}
              empty={<Empty title={t('transfer.diffEmpty')} />}
            />
            {(exportsQuery.data?.total ?? 0) > PAGE_SIZE ? (
              <div className="mt-3 flex justify-end">
                <Pagination currentPage={exportPage} pageSize={PAGE_SIZE} total={exportsQuery.data?.total ?? 0} showTotal onPageChange={setExportPage} />
              </div>
            ) : null}
          </>
        )}
      </Card>
    </div>
  );
}
