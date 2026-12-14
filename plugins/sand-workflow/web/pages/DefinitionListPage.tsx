import { useState } from 'react';
import {
  Button,
  Card,
  Input,
  Modal,
  Popconfirm,
  Select,
  SideSheet,
  Space,
  Spin,
  Table,
  Tag,
  Toast,
  Typography,
} from '@douyinfe/semi-ui';
import { useInfiniteQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';

import { useCan } from '@/hooks/useCan';
import { isAdminApiError } from '@/lib/adminClient';

import {
  deleteDefinition,
  disableDefinition,
  disableVersion,
  enableDefinition,
  listDefinitions,
  listVersions,
} from '../api';
import type { WorkflowDefinition, WorkflowVersion } from '../types';

function errorMessage(error: unknown, fallback: string): string {
  if (isAdminApiError(error) && error.message) {
    return error.message;
  }
  return fallback;
}

interface VersionsDrawerProps {
  definition: WorkflowDefinition | null;
  onClose: () => void;
}

function VersionsDrawer({ definition, onClose }: VersionsDrawerProps) {
  const { t } = useTranslation('plugin-sand-workflow');
  const canDisable = useCan('sand_workflow:definition:disable');
  const queryClient = useQueryClient();

  const queryKey = ['sand-workflow', 'versions', definition?.id] as const;
  const versionsQuery = useInfiniteQuery({
    queryKey,
    queryFn: ({ pageParam }) => listVersions(definition?.id ?? '', pageParam),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.next_cursor ?? undefined,
    enabled: definition !== null,
  });

  const items: WorkflowVersion[] = versionsQuery.data?.pages.flatMap((page) => page.items) ?? [];

  async function handleDisableVersion(version: WorkflowVersion) {
    if (!definition) {
      return;
    }
    try {
      await disableVersion(definition.id, version.id);
      Toast.success(t('common.operateSuccess'));
      void queryClient.invalidateQueries({ queryKey });
    } catch (error) {
      Toast.error(errorMessage(error, t('common.operateFailed')));
    }
  }

  return (
    <SideSheet
      title={t('definition.versionsTitle')}
      visible={definition !== null}
      onCancel={onClose}
      width={560}
    >
      <Table
        dataSource={items}
        loading={versionsQuery.isPending}
        pagination={false}
        rowKey="id"
        columns={[
          {
            title: t('definition.versionNumber'),
            dataIndex: 'revision',
            render: (revision: number) => t('definition.versionLabel', { number: revision }),
          },
          {
            title: t('common.status'),
            dataIndex: 'state',
            render: (state: string) =>
              state === 'published' ? (
                <Tag color="green">{t('definition.versionStatePublished')}</Tag>
              ) : (
                <Tag color="grey">{t('definition.versionStateRetired')}</Tag>
              ),
          },
          { title: t('definition.versionTime'), dataIndex: 'publish_time' },
          {
            title: t('common.actions'),
            render: (_: unknown, record: WorkflowVersion) =>
              canDisable && record.state === 'published' ? (
                <Popconfirm
                  title={t('common.confirm')}
                  content={t('definition.versionDisableConfirm')}
                  onConfirm={() => void handleDisableVersion(record)}
                >
                  <Button type="danger" size="small" theme="borderless">
                    {t('definition.versionDisable')}
                  </Button>
                </Popconfirm>
              ) : null,
          },
        ]}
      />
      {versionsQuery.hasNextPage ? (
        <Button
          block
          style={{ marginTop: 12 }}
          onClick={() => void versionsQuery.fetchNextPage()}
          loading={versionsQuery.isFetchingNextPage}
        >
          {t('common.loadMore')}
        </Button>
      ) : null}
    </SideSheet>
  );
}

export default function DefinitionListPage() {
  const { t } = useTranslation('plugin-sand-workflow');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const canCreate = useCan('sand_workflow:definition:create');
  const canPublish = useCan('sand_workflow:definition:publish');
  const canUpdate = useCan('sand_workflow:definition:update');
  const canDisable = useCan('sand_workflow:definition:disable');
  const canDelete = useCan('sand_workflow:definition:delete');

  const [keywordInput, setKeywordInput] = useState('');
  const [filters, setFilters] = useState<{ keyword?: string; status?: number }>({});
  const [versionsOf, setVersionsOf] = useState<WorkflowDefinition | null>(null);

  const listQueryKey = ['sand-workflow', 'definitions', filters] as const;
  const listQuery = useInfiniteQuery({
    queryKey: listQueryKey,
    queryFn: ({ pageParam }) =>
      listDefinitions({ keyword: filters.keyword, status: filters.status, cursor: pageParam }),
    initialPageParam: undefined as string | undefined,
    getNextPageParam: (last) => last.next_cursor ?? undefined,
  });

  const items: WorkflowDefinition[] = listQuery.data?.pages.flatMap((page) => page.items) ?? [];

  function handleSearch() {
    setFilters((prev) => ({ ...prev, keyword: keywordInput || undefined }));
  }

  function handleStatusChange(value: unknown) {
    setFilters((prev) => ({ ...prev, status: value as number | undefined }));
  }

  async function runAction(action: () => Promise<unknown>) {
    try {
      await action();
      Toast.success(t('common.operateSuccess'));
      void queryClient.invalidateQueries({ queryKey: ['sand-workflow', 'definitions'] });
    } catch (error) {
      Toast.error(errorMessage(error, t('common.operateFailed')));
    }
  }

  function handleDelete(record: WorkflowDefinition) {
    Modal.confirm({
      title: t('common.deleteConfirmTitle'),
      content: t('common.deleteConfirmContent'),
      okButtonProps: { type: 'danger' },
      onOk: () => runAction(() => deleteDefinition(record.id)),
    });
  }

  return (
    <Card title={t('definition.listTitle')}>
      <Space style={{ marginBottom: 16 }} wrap>
        <Input
          value={keywordInput}
          onChange={setKeywordInput}
          placeholder={t('definition.searchPlaceholder')}
          style={{ width: 220 }}
          onEnterPress={handleSearch}
          showClear
        />
        <Select
          value={filters.status}
          onChange={handleStatusChange}
          placeholder={t('definition.statusFilterPlaceholder')}
          style={{ width: 160 }}
          showClear
          optionList={[
            { value: 1, label: t('common.statusEnabled') },
            { value: 2, label: t('common.statusDisabled') },
          ]}
        />
        <Button theme="solid" onClick={handleSearch}>
          {t('common.search')}
        </Button>
        {canCreate ? (
          <Button type="primary" theme="solid" onClick={() => navigate('/plugin/sand-workflow/designer')}>
            {t('common.create')}
          </Button>
        ) : null}
      </Space>

      <Spin spinning={listQuery.isPending}>
        <Table
          dataSource={items}
          pagination={false}
          rowKey="id"
          columns={[
            { title: t('definition.name'), dataIndex: 'name' },
            { title: t('definition.code'), dataIndex: 'code' },
            {
              title: t('common.status'),
              dataIndex: 'status',
              render: (value: number) =>
                value === 1 ? (
                  <Tag color="green">{t('common.statusEnabled')}</Tag>
                ) : (
                  <Tag color="grey">{t('common.statusDisabled')}</Tag>
                ),
            },
            {
              title: t('definition.latestVersion'),
              dataIndex: 'current_version_id',
              render: (value: string | null) => value ?? '-',
            },
            { title: t('definition.createTime'), dataIndex: 'create_time' },
            {
              title: t('common.actions'),
              width: 340,
              render: (_: unknown, record: WorkflowDefinition) => (
                <Space wrap>
                  {canPublish ? (
                    <Button
                      size="small"
                      theme="borderless"
                      onClick={() => navigate(`/plugin/sand-workflow/designer/${record.id}`)}
                    >
                      {t('definition.design')}
                    </Button>
                  ) : null}
                  <Button size="small" theme="borderless" onClick={() => setVersionsOf(record)}>
                    {t('definition.versions')}
                  </Button>
                  {record.status === 1 && canDisable ? (
                      <Button
                        size="small"
                        theme="borderless"
                        type="warning"
                        onClick={() => void runAction(() => disableDefinition(record.id))}
                      >
                        {t('common.disable')}
                      </Button>
                    ) : null}
                  {record.status !== 1 && canUpdate ? (
                    <Button
                      size="small"
                      theme="borderless"
                      type="primary"
                      onClick={() => void runAction(() => enableDefinition(record.id))}
                    >
                      {t('common.enable')}
                    </Button>
                  ) : null}
                  {canDelete ? (
                    <Button
                      size="small"
                      theme="borderless"
                      type="danger"
                      onClick={() => handleDelete(record)}
                    >
                      {t('common.delete')}
                    </Button>
                  ) : null}
                </Space>
              ),
            },
          ]}
          empty={<Typography.Text type="tertiary">{t('common.empty')}</Typography.Text>}
        />
      </Spin>
      {listQuery.hasNextPage ? (
        <Button
          block
          style={{ marginTop: 12 }}
          onClick={() => void listQuery.fetchNextPage()}
          loading={listQuery.isFetchingNextPage}
        >
          {t('common.loadMore')}
        </Button>
      ) : items.length > 0 ? (
        <Typography.Text type="tertiary" size="small" style={{ display: 'block', marginTop: 12, textAlign: 'center' }}>
          {t('common.noMore')}
        </Typography.Text>
      ) : null}

      <VersionsDrawer definition={versionsOf} onClose={() => setVersionsOf(null)} />
    </Card>
  );
}
