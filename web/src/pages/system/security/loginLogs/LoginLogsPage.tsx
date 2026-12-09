import { useMemo, useState } from 'react';

import {
  Banner,
  Button,
  DatePicker,
  Descriptions,
  Pagination,
  Select,
  SideSheet,
  Table,
  Tag,
  Typography,
} from '@douyinfe/semi-ui';
import { IconEyeOpened, IconRefresh } from '@douyinfe/semi-icons';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { listLoginLogs, type LoginLog, type LoginResultFilter } from '@/api/v1/loginLogs';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useUrlQuery, type UrlQueryFields } from '@/hooks/useUrlQuery';
import { isAdminForbidden } from '@/lib/adminError';
import { formatDateTime } from '@/lib/format';
import { toDateKey } from '../dateKey';

const PAGE_SIZE = 10;

const URL_FIELDS: UrlQueryFields = {
  login_time_from: {},
  login_time_to: {},
  result: {},
  page: { defaultValue: 1, kind: 'number' },
};


export function LoginLogsPage() {
  const { t } = useTranslation('securityLogs');
  const queryClient = useQueryClient();
  const { values, setValues } = useUrlQuery(URL_FIELDS);

  const from = (values.login_time_from as string | undefined) ?? '';
  const to = (values.login_time_to as string | undefined) ?? '';
  const result = values.result as LoginResultFilter | undefined;
  const page = (values.page as number | undefined) ?? 1;

  const listQuery = useQuery({
    queryKey: ['v1', 'login-logs', { from, to, result, page }],
    queryFn: () =>
      listLoginLogs({
        login_time_from: from || undefined,
        login_time_to: to || undefined,
        result,
        page,
        page_size: PAGE_SIZE,
      }),
  });
  const logs = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);
  const total = listQuery.data?.total ?? 0;
  const [detail, setDetail] = useState<LoginLog | null>(null);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'login-logs'] });
  };

  const clearFilters = () => {
    setValues({ login_time_from: undefined, login_time_to: undefined, result: undefined, page: 1 });
  };

  const columns: ColumnProps<LoginLog>[] = [
    {
      title: t('login.columns.loginTime'),
      dataIndex: 'login_time',
      width: 150,
      render: (value) => formatDateTime(String(value ?? '')),
    },
    {
      title: t('login.columns.account'),
      dataIndex: 'username_input',
      width: 130,
    },
    {
      title: t('login.columns.nickname'),
      dataIndex: 'nickname',
      width: 110,
      render: (value) => (value ? String(value) : t('login.detail.unknownName')),
    },
    {
      title: t('login.columns.result'),
      dataIndex: 'succeeded',
      width: 110,
      render: (value) =>
        value ? (
          <Tag color="green">{t('login.results.succeeded')}</Tag>
        ) : (
          <Tag color="red">{t('login.results.failed')}</Tag>
        ),
    },
    {
      title: t('login.columns.location'),
      dataIndex: 'location',
      width: 120,
    },
    {
      title: t('login.columns.device'),
      dataIndex: 'device_label',
      render: (value) => (
        <Typography.Text ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
      ),
    },
    {
      title: t('login.columns.actions'),
      dataIndex: 'actions',
      width: 110,
      render: (_value, item) => (
        <Button
          size="small"
          theme="borderless"
          icon={<IconEyeOpened />}
          onClick={() => setDetail(item)}
        >
          {t('login.actions.detail')}
        </Button>
      ),
    },
  ];

  const filtering = Boolean(from || to || result);

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('login.title')}
        subtitle={t('login.subtitle')}
        extra={
          <Button icon={<IconRefresh />} loading={listQuery.isFetching} onClick={refresh}>
            {t('login.actions.refresh')}
          </Button>
        }
      />

      {listQuery.data ? (
        <Banner
          type="info"
          fullMode={false}
          closeIcon={null}
          description={t(listQuery.data.scope === 'all' ? 'login.scopeAll' : 'login.scopeMine')}
        />
      ) : null}

      <div className="flex flex-wrap items-center gap-3">
        <DatePicker
          type="dateRange"
          placeholder={[t('login.search.timeFrom'), t('login.search.timeTo')]}
          value={from && to ? [from, to] : undefined}
          showClear
          onChange={(_dates, dateString) => {
            const pair = Array.isArray(dateString) ? dateString : [];
            setValues({
              login_time_from: toDateKey(pair[0]),
              login_time_to: toDateKey(pair[1]),
              page: 1,
            });
          }}
        />
        <Select
          value={result ?? ''}
          placeholder={t('login.search.resultAll')}
          style={{ width: 140 }}
          onChange={(value) => {
            const next = String(value ?? '');
            setValues({ result: next || undefined, page: 1 });
          }}
          optionList={[
            { label: t('login.search.resultAll'), value: '' },
            { label: t('login.results.succeeded'), value: 'succeeded' },
            { label: t('login.results.failed'), value: 'failed' },
          ]}
        />
        {filtering ? (
          <Button theme="borderless" type="tertiary" onClick={clearFilters}>
            {t('login.search.clear')}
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
            empty={<Empty title={t('login.empty')} description={t('login.emptyDesc')} />}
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

      <SideSheet
        visible={detail !== null}
        width={460}
        title={t('login.detail.title')}
        onCancel={() => setDetail(null)}
        footer={
          <Button onClick={() => setDetail(null)}>{t('login.actions.close')}</Button>
        }
      >
        {detail ? (
          <Descriptions align="left">
            <Descriptions.Item itemKey={t('login.detail.account')}>
              {detail.username_input}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.nickname')}>
              {detail.nickname ?? t('login.detail.unknownName')}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.result')}>
              <Tag color={detail.succeeded ? 'green' : 'red'}>
                {t(detail.succeeded ? 'login.results.succeeded' : 'login.results.failed')}
              </Tag>
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.reason')}>
              {detail.reason ? t(`login.reasons.${detail.reason}`) : t('login.detail.noReason')}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.time')}>
              {formatDateTime(detail.login_time)}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.location')}>
              {detail.location}
            </Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.ip')}>{detail.ip}</Descriptions.Item>
            <Descriptions.Item itemKey={t('login.detail.device')}>
              {detail.device_label}
            </Descriptions.Item>
          </Descriptions>
        ) : null}
      </SideSheet>
    </div>
  );
}
