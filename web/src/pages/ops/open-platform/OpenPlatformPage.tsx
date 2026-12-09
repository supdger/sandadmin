import { useState } from 'react';

import {
  Button,
  Card,
  Input,
  Modal,
  Pagination,
  Table,
  Tabs,
  Tag,
  TextArea,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { IconCopy, IconPlus, IconRefresh } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { opsApi, type ApiKeyItem, type IssuedApiKey, type WebhookDelivery } from '@/api/v1/ops';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { formatDateTime } from '@/lib/format';

const PAGE_SIZE = 20;

function lines(value: string): string[] {
  return value
    .split('\n')
    .map((item) => item.trim())
    .filter(Boolean);
}

function timeText(value: unknown): string {
  return value ? formatDateTime(String(value)) : '—';
}

/** 开放平台：API 密钥签发/轮换与 Webhook 投递日志。 */
export function OpenPlatformPage() {
  const { t } = useTranslation('ops');
  const queryClient = useQueryClient();
  const canIssue = useCan('ops:open-platform:issue');
  const canRotate = useCan('ops:open-platform:rotate');
  const canRevoke = useCan('ops:open-platform:revoke');
  const [tab, setTab] = useState('keys');
  const [keyPage, setKeyPage] = useState(1);
  const [deliveryPage, setDeliveryPage] = useState(1);
  const [issueOpen, setIssueOpen] = useState(false);
  const [name, setName] = useState('');
  const [scopes, setScopes] = useState('');
  const [issued, setIssued] = useState<IssuedApiKey | null>(null);

  const keysQuery = useQuery({
    queryKey: ['ops', 'api-keys', keyPage],
    queryFn: () => opsApi.listApiKeys({ page: keyPage, page_size: PAGE_SIZE }),
  });
  const deliveriesQuery = useQuery({
    queryKey: ['ops', 'webhook-deliveries', deliveryPage],
    queryFn: () => opsApi.listWebhookDeliveries({ page: deliveryPage, page_size: PAGE_SIZE }),
    enabled: tab === 'deliveries',
    refetchInterval: (query) =>
      (query.state.data?.items ?? []).some((item) => item.state === 'queued' || item.state === 'delivering') ? 3_000 : false,
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['ops', 'api-keys'] });
    void queryClient.invalidateQueries({ queryKey: ['ops', 'webhook-deliveries'] });
  };

  const submitError = (error: unknown) => {
    Toast.error(adminErrorMessage(error, t('openPlatform.errors.submitFailed')));
  };

  const issue = useMutation({
    mutationFn: () => opsApi.issueApiKey({ name: name.trim(), scopes: lines(scopes) }),
    onSuccess: (result) => {
      setIssued(result);
      setIssueOpen(false);
      setName('');
      setScopes('');
      Toast.success(t('openPlatform.success.issued'));
      refresh();
    },
    onError: submitError,
  });
  const rotate = useMutation({
    mutationFn: (id: string) => opsApi.rotateApiKey(id),
    onSuccess: (result) => {
      setIssued(result);
      Toast.success(t('openPlatform.success.rotated'));
      refresh();
    },
    onError: submitError,
  });
  const revoke = useMutation({
    mutationFn: (id: string) => opsApi.revokeApiKey(id),
    onSuccess: () => {
      Toast.success(t('openPlatform.success.revoked'));
      refresh();
    },
    onError: submitError,
  });

  const keyColumns: ColumnProps<ApiKeyItem>[] = [
    { title: t('openPlatform.columns.keyId'), dataIndex: 'key_id', render: (value) => <Typography.Text code>{String(value ?? '')}</Typography.Text> },
    { title: t('openPlatform.columns.name'), dataIndex: 'name' },
    {
      title: t('openPlatform.columns.scopes'),
      dataIndex: 'scopes',
      render: (value) => (Array.isArray(value) ? value.map((scope) => <Tag key={String(scope)} size="small">{String(scope)}</Tag>) : '—'),
    },
    {
      title: t('openPlatform.columns.state'),
      dataIndex: 'state',
      render: (value) => {
        const key = String(value ?? '');
        return <Tag color={key === 'active' ? 'green' : key === 'rotating' ? 'orange' : 'grey'}>{t(`openPlatform.states.${key}`)}</Tag>;
      },
    },
    { title: t('openPlatform.columns.createTime'), dataIndex: 'create_time', render: timeText },
    { title: t('openPlatform.columns.lastUsedTime'), dataIndex: 'last_used_time', render: timeText },
    {
      title: t('openPlatform.columns.actions'),
      dataIndex: 'actions',
      render: (_value, item) => (
        <span className="flex items-center gap-1">
          <Button
            size="small"
            theme="borderless"
            disabled={!canRotate || item.state === 'revoked'}
            onClick={() => rotate.mutate(item.id)}
          >
            {t('openPlatform.rotate')}
          </Button>
          <Button
            size="small"
            theme="borderless"
            type="danger"
            disabled={!canRevoke || item.state === 'revoked'}
            onClick={() =>
              confirmDanger({
                title: t('openPlatform.revokeConfirmTitle'),
                content: t('openPlatform.revokeConfirmContent'),
                okText: t('openPlatform.revoke'),
                cancelText: t('transfer.cancel'),
                onOk: () => revoke.mutate(item.id),
              })
            }
          >
            {t('openPlatform.revoke')}
          </Button>
        </span>
      ),
    },
  ];

  const deliveryColumns: ColumnProps<WebhookDelivery>[] = [
    { title: t('openPlatform.columns.topic'), dataIndex: 'topic' },
    {
      title: t('openPlatform.columns.targetUrl'),
      dataIndex: 'target_url',
      render: (value) => <Typography.Text ellipsis={{ rows: 1, showTooltip: true }}>{String(value ?? '')}</Typography.Text>,
    },
    {
      title: t('openPlatform.columns.deliveryState'),
      dataIndex: 'state',
      render: (value) => {
        const key = String(value ?? '');
        return (
          <Tag color={key === 'succeeded' ? 'green' : key === 'failed' || key === 'blocked' ? 'red' : 'blue'}>
            {t(`openPlatform.deliveryStates.${key}`)}
          </Tag>
        );
      },
    },
    { title: t('openPlatform.columns.responseStatus'), dataIndex: 'response_status', render: (value) => value ?? '—' },
    { title: t('openPlatform.columns.attempt'), dataIndex: 'attempt' },
    {
      title: t('openPlatform.columns.error'),
      dataIndex: 'error_message',
      render: (value) => (
        <Typography.Text type="danger" ellipsis={{ rows: 1, showTooltip: true }}>
          {value ? String(value) : '—'}
        </Typography.Text>
      ),
    },
    { title: t('openPlatform.columns.finishTime'), dataIndex: 'finish_time', render: timeText },
  ];

  const copySecret = async () => {
    if (!issued) return;
    await navigator.clipboard.writeText(issued.secret);
    Toast.success(t('openPlatform.copied'));
  };

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('openPlatform.title')}
        subtitle={t('openPlatform.subtitle')}
        extra={
          <div className="flex gap-2">
            <Button icon={<IconRefresh />} onClick={refresh}>{t('taskCenter.refresh')}</Button>
            {canIssue ? (
              <Button theme="solid" icon={<IconPlus />} onClick={() => setIssueOpen(true)}>
                {t('openPlatform.issue')}
              </Button>
            ) : null}
          </div>
        }
      />

      <Tabs activeKey={tab} onChange={setTab} type="line">
        <Tabs.TabPane tab={t('openPlatform.keys')} itemKey="keys" />
        <Tabs.TabPane tab={t('openPlatform.deliveries')} itemKey="deliveries" />
      </Tabs>

      {tab === 'keys' ? (
        keysQuery.isError ? (
          <ErrorState kind="error" error={keysQuery.error} onRetry={refresh} showHome={false} title={t('openPlatform.errors.loadFailed')} />
        ) : (
          <Card>
            <Table
              columns={keyColumns}
              dataSource={keysQuery.data?.items ?? []}
              rowKey="id"
              loading={keysQuery.isPending}
              pagination={false}
              empty={<Empty title={t('openPlatform.keys')} />}
            />
            {(keysQuery.data?.total ?? 0) > PAGE_SIZE ? (
              <div className="mt-3 flex justify-end">
                <Pagination currentPage={keyPage} pageSize={PAGE_SIZE} total={keysQuery.data?.total ?? 0} showTotal onPageChange={setKeyPage} />
              </div>
            ) : null}
          </Card>
        )
      ) : (
        <Card>
          <Table
            columns={deliveryColumns}
            dataSource={deliveriesQuery.data?.items ?? []}
            rowKey="id"
            loading={deliveriesQuery.isPending}
            pagination={false}
            empty={<Empty title={t('openPlatform.deliveries')} />}
          />
          {(deliveriesQuery.data?.total ?? 0) > PAGE_SIZE ? (
            <div className="mt-3 flex justify-end">
              <Pagination currentPage={deliveryPage} pageSize={PAGE_SIZE} total={deliveriesQuery.data?.total ?? 0} showTotal onPageChange={setDeliveryPage} />
            </div>
          ) : null}
        </Card>
      )}

      <Modal
        title={t('openPlatform.issue')}
        visible={issueOpen}
        onCancel={() => setIssueOpen(false)}
        onOk={() => issue.mutate()}
        okButtonProps={{ loading: issue.isPending, disabled: !name.trim() || !lines(scopes).length }}
        cancelText={t('transfer.cancel')}
      >
        <div className="flex flex-col gap-3">
          <Input value={name} onChange={setName} placeholder={t('openPlatform.name')} />
          <TextArea value={scopes} onChange={setScopes} rows={4} placeholder={t('openPlatform.scopes')} />
        </div>
      </Modal>

      <Modal
        title={t('openPlatform.issuedTitle')}
        visible={issued !== null}
        onCancel={() => setIssued(null)}
        footer={
          <Button theme="solid" onClick={() => setIssued(null)}>
            {t('transfer.cancel')}
          </Button>
        }
      >
        <div className="flex flex-col gap-3">
          <Typography.Text>{t('openPlatform.issuedContent')}</Typography.Text>
          <Typography.Text code copyable={{ content: issued?.secret ?? '' }}>
            {issued?.secret ?? ''}
          </Typography.Text>
          <Button icon={<IconCopy />} onClick={() => void copySecret()}>
            {t('openPlatform.copy')}
          </Button>
        </div>
      </Modal>
    </div>
  );
}
