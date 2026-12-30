import { useMemo, useState } from 'react';

import {
  Button,
  DatePicker,
  Input,
  Pagination,
  Select,
  Table,
  Tag,
  Typography,
} from '@douyinfe/semi-ui';
import { IconSearch } from '@douyinfe/semi-icons';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  listAuditLogs,
  listAuditModuleOptions,
  type AuditLogItem,
} from '@/api/v1/logs';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { formatDateTime } from '@/lib/format';
import { LogDetailSheet } from './LogDetailSheet';
import { toDayEndIso, toDayStartIso } from './dateOnly';
import { useLogQueryState } from './useLogQueryState';

const RESULT_OPTIONS = ['success', 'failed'] as const;

/** 操作审计日志：只读查询、模块与时间筛选、分页和详情查看。 */
export function AuditLogsPage() {
  const { t } = useTranslation('logs');
  const state = useLogQueryState();
  const [detail, setDetail] = useState<AuditLogItem | null>(null);

  const optionsQuery = useQuery({
    queryKey: ['v1', 'audit-logs', 'module-options'],
    queryFn: listAuditModuleOptions,
    staleTime: 60_000,
  });
  const moduleNames = useMemo(() => {
    const names = new Map<string, string>();
    for (const item of optionsQuery.data?.items ?? []) {
      names.set(item.key, item.name);
    }
    return names;
  }, [optionsQuery.data]);

  const logsQuery = useQuery({
    queryKey: [
      'v1',
      'audit-logs',
      {
        keyword: state.keyword,
        result: state.result,
        module: state.module,
        start_time: state.startTime,
        end_time: state.endTime,
        page: state.page,
        page_size: state.pageSize,
      },
    ],
    queryFn: () =>
      listAuditLogs({
        keyword: state.keyword || undefined,
        result: state.result,
        module: state.module,
        start_time: state.startTime,
        end_time: state.endTime,
        page: state.page,
        page_size: state.pageSize,
      }),
    placeholderData: (previous) => previous,
  });

  const items = logsQuery.data?.items ?? [];
  const total = logsQuery.data?.total ?? 0;

  const columns = useMemo<ColumnProps<AuditLogItem>[]>(
    () => [
      {
        title: t('table.actor'),
        dataIndex: 'actor_name',
        width: 130,
        render: (value: string) => <Typography.Text strong>{value || '-'}</Typography.Text>,
      },
      {
        title: t('table.module'),
        dataIndex: 'module',
        width: 130,
        render: (value: string) => <Tag>{moduleNames.get(value) ?? value}</Tag>,
      },
      {
        title: t('table.action'),
        dataIndex: 'action_text',
        width: 280,
        render: (value: string) => (
          <Typography.Text ellipsis={{ showTooltip: true }} style={{ width: 250 }}>
            {value}
          </Typography.Text>
        ),
      },
      {
        title: t('table.target'),
        dataIndex: 'target_label',
        width: 190,
        render: (value: string, record) => (
          <Typography.Text ellipsis={{ showTooltip: true }} style={{ width: 160 }}>
            {value || record.target_id || '-'}
          </Typography.Text>
        ),
      },
      {
        title: t('table.result'),
        dataIndex: 'succeeded',
        width: 90,
        render: (value: boolean) => (
          <Tag color={value ? 'green' : 'red'}>{t(value ? 'result.success' : 'result.failed')}</Tag>
        ),
      },
      {
        title: t('table.ip'),
        dataIndex: 'ip',
        width: 140,
        render: (value: string | null) => value ?? '-',
      },
      {
        title: t('table.createTime'),
        dataIndex: 'create_time',
        width: 160,
        render: (value: string | null) => formatDateTime(value) || '-',
      },
      {
        title: t('table.detail'),
        width: 90,
        fixed: 'right',
        render: (_: unknown, record) => (
          <Button type="primary" theme="borderless" size="small" onClick={() => setDetail(record)}>
            {t('table.detail')}
          </Button>
        ),
      },
    ],
    [moduleNames, t],
  );

  const firstLoading = logsQuery.isPending && !logsQuery.data;

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <PageHeader title={t('auditTitle')} subtitle={t('auditSubtitle')} />

      <div className="flex flex-wrap items-center gap-3">
        <Input
          prefix={<IconSearch />}
          placeholder={t('filters.keywordAudit')}
          value={state.keywordInput}
          onChange={state.setKeywordInput}
          showClear
          className="w-64"
        />
        <Select
          placeholder={t('filters.moduleAll')}
          value={state.module}
          showClear
          filter
          className="w-40"
          loading={optionsQuery.isPending}
          onChange={(value) => state.setValues({ module: (value as string) || undefined, page: 1 })}
          optionList={(optionsQuery.data?.items ?? []).map((item) => ({
            value: item.key,
            label: item.name,
          }))}
        />
        <Select
          placeholder={t('filters.resultAll')}
          value={state.result}
          showClear
          className="w-32"
          onChange={(value) => state.setValues({ result: (value as string) || undefined, page: 1 })}
          optionList={RESULT_OPTIONS.map((value) => ({
            value,
            label: t(`result.${value}`),
          }))}
        />
        <DatePicker
          type="dateRange"
          placeholder={[t('filters.startDate'), t('filters.endDate')]}
          value={state.startTime && state.endTime ? [state.startTime, state.endTime] : undefined}
          showClear
          onChange={(_dates, dateString) => {
            const pair = Array.isArray(dateString) ? dateString : [];
            state.setValues({
              start_time: toDayStartIso(pair[0]),
              end_time: toDayEndIso(pair[1]),
              page: 1,
            });
          }}
        />
        {state.hasFilters ? (
          <Button theme="borderless" type="tertiary" onClick={state.clearFilters}>
            {t('filters.clear')}
          </Button>
        ) : null}
        <Typography.Text type="secondary" size="small" className="ml-auto">
          {t('readonlyTip')}
        </Typography.Text>
      </div>

      {logsQuery.isError || logsQuery.isPaused ? (
        <ErrorState
          kind="error"
          error={logsQuery.error}
          paused={logsQuery.isPaused}
          showHome={false}
          onRetry={() => void logsQuery.refetch()}
        />
      ) : firstLoading ? (
        <Table<AuditLogItem> columns={columns} dataSource={[]} loading rowKey="id" pagination={false} />
      ) : items.length === 0 ? (
        <Empty
          title={state.hasFilters ? t('empty.noResult') : t('empty.auditTitle')}
          description={state.hasFilters ? undefined : t('empty.auditDesc')}
        >
          {state.hasFilters ? <Button onClick={state.clearFilters}>{t('filters.clear')}</Button> : null}
        </Empty>
      ) : (
        <>
          <Table<AuditLogItem>
            columns={columns}
            dataSource={items}
            rowKey="id"
            loading={logsQuery.isFetching && !firstLoading}
            pagination={false}
            scroll={{ x: 1240 }}
          />
          {total > state.pageSize || state.page > 1 ? (
            <div className="flex justify-end">
              <Pagination
                total={total}
                currentPage={state.page}
                pageSize={state.pageSize}
                pageSizeOpts={[10, 20, 50, 100]}
                onChange={(page, pageSize) => state.setValues({ page, page_size: pageSize })}
                showTotal
                showSizeChanger
              />
            </div>
          ) : null}
        </>
      )}

      <LogDetailSheet
        item={detail}
        moduleName={detail ? moduleNames.get(detail.module) : undefined}
        onClose={() => setDetail(null)}
      />
    </div>
  );
}
