import { useEffect, useMemo, useRef, useState } from 'react';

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
import { IconEyeOpened, IconRefresh, IconSearch } from '@douyinfe/semi-icons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listAuditLogs, listAuditModuleOptions, type AuditLog } from '@/api/v1/auditLogs';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useUrlQuery, type UrlQueryFields } from '@/hooks/useUrlQuery';
import { isAdminForbidden } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { toDateKey } from '../dateKey';
import { AuditDetailDrawer } from './AuditDetailDrawer';

const PAGE_SIZE = 10;

const URL_FIELDS: UrlQueryFields = {
  create_time_from: {},
  create_time_to: {},
  actor: {},
  module: {},
  page: { defaultValue: 1, kind: 'number' },
};


export function AuditLogsPage() {
  const { t } = useTranslation('securityLogs');
  const queryClient = useQueryClient();
  const { values, setValues } = useUrlQuery(URL_FIELDS);

  const from = (values.create_time_from as string | undefined) ?? '';
  const to = (values.create_time_to as string | undefined) ?? '';
  const actor = (values.actor as string | undefined) ?? '';
  const module = values.module as string | undefined;
  const page = (values.page as number | undefined) ?? 1;

  const [actorInput, setActorInput] = useState(actor);
  const lastPushed = useRef(actor);
  useEffect(() => {
    if (actor !== lastPushed.current) {
      lastPushed.current = actor;
      setActorInput(actor);
    }
  }, [actor]);
  useEffect(() => {
    const timer = setTimeout(() => {
      const next = actorInput.trim();
      if (next !== actor) {
        lastPushed.current = next;
        setValues({ actor: next || undefined, page: 1 });
      }
    }, 300);
    return () => clearTimeout(timer);
  }, [actorInput, actor, setValues]);

  const moduleQuery = useQuery({
    queryKey: ['v1', 'audit-log-module-options'],
    queryFn: listAuditModuleOptions,
    staleTime: 60_000,
  });
  const moduleNames = useMemo(
    () => new Map((moduleQuery.data?.items ?? []).map((item) => [item.key, item.name])),
    [moduleQuery.data],
  );
  const moduleLabel = (key: string) => moduleNames.get(key) ?? t('audit.modules.unknown');

  const listQuery = useQuery({
    queryKey: ['v1', 'audit-logs', { from, to, actor, module, page }],
    queryFn: () =>
      listAuditLogs({
        create_time_from: from || undefined,
        create_time_to: to || undefined,
        actor: actor || undefined,
        module,
        page,
        page_size: PAGE_SIZE,
      }),
  });
  const logs = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);
  const total = listQuery.data?.total ?? 0;
  const [detail, setDetail] = useState<AuditLog | null>(null);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'audit-logs'] });
  };

  const clearFilters = () => {
    setActorInput('');
    lastPushed.current = '';
    setValues({
      create_time_from: undefined,
      create_time_to: undefined,
      actor: undefined,
      module: undefined,
      page: 1,
    });
  };

  const columns: ColumnProps<AuditLog>[] = [
    {
      title: t('audit.columns.createTime'),
      dataIndex: 'create_time',
      width: 150,
      render: (value) => formatDateTime(String(value ?? '')),
    },
    {
      title: t('audit.columns.actor'),
      dataIndex: 'actor_name',
      width: 100,
    },
    {
      title: t('audit.columns.module'),
      dataIndex: 'module',
      width: 110,
      render: (value) => moduleLabel(String(value ?? '')),
    },
    {
      title: t('audit.columns.action'),
      dataIndex: 'action_text',
      render: (value) => (
        <Typography.Text ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
      ),
    },
    {
      title: t('audit.columns.target'),
      dataIndex: 'target_label',
      width: 120,
    },
    {
      title: t('audit.columns.result'),
      dataIndex: 'succeeded',
      width: 90,
      render: (value) =>
        value ? (
          <Tag color="green">{t('audit.results.succeeded')}</Tag>
        ) : (
          <Tag color="red">{t('audit.results.failed')}</Tag>
        ),
    },
    {
      title: t('audit.columns.actions'),
      dataIndex: 'actions',
      width: 140,
      render: (_value, item) => (
        <Button
          size="small"
          theme="borderless"
          icon={<IconEyeOpened />}
          onClick={() => setDetail(item)}
        >
          {t('audit.actions.detail')}
        </Button>
      ),
    },
  ];

  const filtering = Boolean(from || to || actor || module);

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('audit.title')}
        subtitle={t('audit.subtitle')}
        extra={
          <Button icon={<IconRefresh />} loading={listQuery.isFetching} onClick={refresh}>
            {t('audit.actions.refresh')}
          </Button>
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <DatePicker
          type="dateRange"
          placeholder={[t('audit.search.timeFrom'), t('audit.search.timeTo')]}
          value={from && to ? [from, to] : undefined}
          showClear
          onChange={(_dates, dateString) => {
            const pair = Array.isArray(dateString) ? dateString : [];
            setValues({
              create_time_from: toDateKey(pair[0]),
              create_time_to: toDateKey(pair[1]),
              page: 1,
            });
          }}
        />
        <Input
          prefix={<IconSearch />}
          value={actorInput}
          placeholder={t('audit.search.actorPlaceholder')}
          showClear
          style={{ width: 180 }}
          onChange={(value) => setActorInput(value)}
        />
        <Select
          value={module ?? ''}
          placeholder={t('audit.search.typeAll')}
          style={{ width: 140 }}
          onChange={(value) => {
            const next = String(value ?? '');
            setValues({ module: next || undefined, page: 1 });
          }}
          optionList={[
            { label: t('audit.search.typeAll'), value: '' },
            ...(moduleQuery.data?.items ?? []).map((item) => ({ label: item.name, value: item.key })),
          ]}
        />
        {filtering ? (
          <Button theme="borderless" type="tertiary" onClick={clearFilters}>
            {t('audit.search.clear')}
          </Button>
        ) : null}
      </div>

      {listQuery.isPending ? (
        <Table columns={columns} dataSource={[]} loading pagination={false} />
      ) : listQuery.isError || listQuery.isPaused ? (
        <ErrorState
          kind={isAdminForbidden(listQuery.error) ? '403' : 'error'}
          error={listQuery.error}
          paused={listQuery.isPaused}
          onRetry={() => void listQuery.refetch()}
          showHome={false}
        />
      ) : (
        <>
          <Table
            columns={columns}
            dataSource={logs}
            rowKey="id"
            pagination={false}
            empty={<Empty title={t('audit.empty')} description={t('audit.emptyDesc')} />}
          />
          {total > PAGE_SIZE ? (
            <div className="flex justify-end">
              <Pagination
                currentPage={page}
                pageSize={PAGE_SIZE}
                total={total}
                showTotal
                onPageChange={(next) => setValues({ page: next <= 1 ? 1 : next })}
              />
            </div>
          ) : null}
        </>
      )}

      <AuditDetailDrawer log={detail} onClose={() => setDetail(null)} />
    </div>
  );
}
