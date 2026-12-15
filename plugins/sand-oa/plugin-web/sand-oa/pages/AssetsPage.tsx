import { useMemo, useState } from 'react';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Input, Pagination, Select, Space, Table, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { IconPlus, IconSearch } from '@douyinfe/semi-icons';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useTranslation } from 'react-i18next';

import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { confirmDanger } from '@/lib/confirmAction';
import { deleteOaAsset, listOaAssets, type OaAsset, type OaLeaseStatus } from '../api/oa';
import { AssetFormModal } from './AssetFormModal';
import { AssetLogsDrawer } from './AssetLogsDrawer';
import { LeaseStatusModal } from './LeaseStatusModal';

function leaseColor(status: OaLeaseStatus): 'blue' | 'orange' | 'green' | 'purple' | 'grey' {
  if (status === 'leased') return 'blue';
  if (status === 'expiring') return 'orange';
  if (status === 'self_use') return 'purple';
  if (status === 'maintenance') return 'grey';
  return 'green';
}

export default function AssetsPage() {
  const { t } = useTranslation('plugin-sand-oa');
  const queryClient = useQueryClient();
  const canCreate = useCan('sand_oa:asset:create');
  const canUpdate = useCan('sand_oa:asset:update');
  const canDelete = useCan('sand_oa:asset:delete');
  const canOverride = useCan('sand_oa:lease_status:override');

  const [keywordInput, setKeywordInput] = useState('');
  const [keyword, setKeyword] = useState('');
  const [assetType, setAssetType] = useState<string>();
  const [leaseStatus, setLeaseStatus] = useState<string>();
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<OaAsset | null>(null);
  const [statusAsset, setStatusAsset] = useState<OaAsset | null>(null);
  const [logsAsset, setLogsAsset] = useState<OaAsset | null>(null);

  const listQuery = useQuery({
    queryKey: ['sand-oa', 'assets', keyword, assetType, leaseStatus, page, pageSize],
    queryFn: () => listOaAssets({
      keyword: keyword || undefined,
      asset_type: assetType,
      lease_status: leaseStatus,
      page,
      page_size: pageSize,
    }),
  });
  const items = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['sand-oa', 'assets'] });
    void queryClient.invalidateQueries({ queryKey: ['sand-oa', 'asset-logs'] });
  };

  const remove = (asset: OaAsset) => {
    confirmDanger({
      title: t('common.delete'),
      content: t('asset.deleteConfirm'),
      okText: t('common.delete'),
      cancelText: t('common.cancel'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteOaAsset(asset.id);
          Toast.success(t('asset.deleted'));
          refresh();
        } catch (error) {
          Toast.error(error instanceof Error ? error.message : t('validation.required'));
        }
      },
    });
  };

  const columns: ColumnProps<OaAsset>[] = [
    { title: t('asset.code'), dataIndex: 'asset_code', width: 130 },
    {
      title: t('asset.name'),
      render: (_: unknown, record: OaAsset) => (
        <Typography.Text strong ellipsis={{ showTooltip: true }}>{record.asset_name}</Typography.Text>
      ),
    },
    { title: t('asset.type'), render: (_: unknown, record: OaAsset) => t(`asset.${record.asset_type}`), width: 100 },
    { title: t('asset.node'), dataIndex: 'spatial_node_id', width: 130 },
    { title: t('asset.area'), dataIndex: 'area', width: 100 },
    {
      title: t('asset.selfUse'),
      width: 80,
      render: (_: unknown, record: OaAsset) => (record.is_self_use ? t('common.yes') : t('common.no')),
    },
    {
      title: t('asset.leaseStatus'),
      width: 130,
      render: (_: unknown, record: OaAsset) => (
        <Space spacing="tight">
          <Tag size="small" color={leaseColor(record.lease_status)}>{t(`status.${record.lease_status}`)}</Tag>
          {record.manual_lease_status ? <Tag size="small" color="orange">{t('asset.manualStatus')}</Tag> : null}
        </Space>
      ),
    },
    {
      title: t('common.actions'),
      width: 280,
      render: (_: unknown, record: OaAsset) => (
        <Space spacing="tight">
          {canUpdate ? <Button size="small" onClick={() => { setEditing(record); setFormOpen(true); }}>{t('common.edit')}</Button> : null}
          {canOverride ? <Button size="small" onClick={() => setStatusAsset(record)}>{t('asset.manualAdjust')}</Button> : null}
          <Button size="small" onClick={() => setLogsAsset(record)}>{t('asset.logs')}</Button>
          {canDelete ? <Button size="small" type="danger" onClick={() => remove(record)}>{t('common.delete')}</Button> : null}
        </Space>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title={t('asset.title')}
        extra={canCreate ? (
          <Button theme="solid" icon={<IconPlus />} onClick={() => { setEditing(null); setFormOpen(true); }}>
            {t('asset.create')}
          </Button>
        ) : null}
      />
      <Space spacing="medium" className="mb-3">
        <Input
          prefix={<IconSearch />}
          value={keywordInput}
          onChange={(value) => setKeywordInput(value)}
          onEnterPress={() => { setKeyword(keywordInput.trim()); setPage(1); }}
          placeholder={t('common.keyword')}
          showClear
          style={{ width: 240 }}
        />
        <Select
          value={assetType}
          onChange={(value) => { setAssetType(value as string | undefined); setPage(1); }}
          placeholder={t('asset.type')}
          showClear
          style={{ width: 140 }}
          optionList={[
            { value: 'room', label: t('asset.room') },
            { value: 'shop', label: t('asset.shop') },
            { value: 'office', label: t('asset.office') },
            { value: 'parking', label: t('asset.parking') },
            { value: 'other', label: t('asset.other') },
          ]}
        />
        <Select
          value={leaseStatus}
          onChange={(value) => { setLeaseStatus(value as string | undefined); setPage(1); }}
          placeholder={t('asset.leaseStatus')}
          showClear
          style={{ width: 150 }}
          optionList={[
            { value: 'vacant', label: t('status.vacant') },
            { value: 'leased', label: t('status.leased') },
            { value: 'expiring', label: t('status.expiring') },
            { value: 'self_use', label: t('status.self_use') },
            { value: 'maintenance', label: t('status.maintenance') },
          ]}
        />
        <Button theme="solid" onClick={() => { setKeyword(keywordInput.trim()); setPage(1); }}>{t('common.search')}</Button>
      </Space>
      {listQuery.isError ? (
        <Typography.Text type="danger">{listQuery.error instanceof Error ? listQuery.error.message : 'error'}</Typography.Text>
      ) : null}
      <Table<OaAsset>
        rowKey="id"
        loading={listQuery.isPending}
        columns={columns}
        dataSource={items}
        pagination={false}
      />
      <div className="mt-3 flex justify-end">
        <Pagination
          total={listQuery.data?.total ?? 0}
          currentPage={page}
          pageSize={pageSize}
          showSizeChanger
          pageSizeOpts={[10, 20, 50]}
          onPageChange={setPage}
          onPageSizeChange={(size) => { setPageSize(size); setPage(1); }}
        />
      </div>
      <AssetFormModal visible={formOpen} asset={editing} onClose={() => setFormOpen(false)} onSaved={refresh} />
      <LeaseStatusModal asset={statusAsset} onClose={() => setStatusAsset(null)} onSaved={refresh} />
      <AssetLogsDrawer asset={logsAsset} onClose={() => setLogsAsset(null)} />
    </div>
  );
}
