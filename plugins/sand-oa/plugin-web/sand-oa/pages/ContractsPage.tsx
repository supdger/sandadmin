import { useMemo, useState } from 'react';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Button, Input, Pagination, Select, Space, Table, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { IconPlus, IconSearch } from '@douyinfe/semi-icons';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useTranslation } from 'react-i18next';

import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { confirmAction, confirmDanger } from '@/lib/confirmAction';
import {
  deleteOaContract,
  listOaAssets,
  listOaContracts,
  transitionOaContract,
  type OaContract,
  type OaContractStatus,
} from '../api/oa';
import { ContractActionModal } from './ContractActionModal';
import { ContractFormModal } from './ContractFormModal';

function contractColor(status: OaContractStatus): 'blue' | 'green' | 'orange' | 'grey' | 'red' {
  if (status === 'active') return 'green';
  if (status === 'draft') return 'grey';
  if (status === 'renewed') return 'blue';
  if (status === 'early_terminated' || status === 'terminated') return 'red';
  return 'orange';
}

export default function ContractsPage() {
  const { t } = useTranslation('plugin-sand-oa');
  const queryClient = useQueryClient();
  const canCreate = useCan('sand_oa:contract:create');
  const canUpdate = useCan('sand_oa:contract:update');
  const canDelete = useCan('sand_oa:contract:delete');
  const canTransition = useCan('sand_oa:contract:transition');

  const [keywordInput, setKeywordInput] = useState('');
  const [keyword, setKeyword] = useState('');
  const [status, setStatus] = useState<string>();
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(10);
  const [formOpen, setFormOpen] = useState(false);
  const [editing, setEditing] = useState<OaContract | null>(null);
  const [action, setAction] = useState<'renew' | 'early-terminate' | 'terminate' | null>(null);
  const [actionContract, setActionContract] = useState<OaContract | null>(null);

  const listQuery = useQuery({
    queryKey: ['sand-oa', 'contracts', keyword, status, page, pageSize],
    queryFn: () => listOaContracts({
      keyword: keyword || undefined,
      contract_status: status,
      page,
      page_size: pageSize,
    }),
  });
  const assetsQuery = useQuery({
    queryKey: ['sand-oa', 'assets', 'contract-page'],
    queryFn: () => listOaAssets({ page: 1, page_size: 100 }),
  });
  const statusByAsset = useMemo(() => {
    const map = new Map<string, string>();
    for (const asset of assetsQuery.data?.items ?? []) {
      map.set(asset.id, asset.lease_status);
    }
    return map;
  }, [assetsQuery.data]);
  const items = useMemo(() => listQuery.data?.items ?? [], [listQuery.data]);

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['sand-oa', 'contracts'] });
    void queryClient.invalidateQueries({ queryKey: ['sand-oa', 'assets'] });
  };

  const showError = (error: unknown) => {
    Toast.error(error instanceof Error ? error.message : t('validation.required'));
  };

  const activate = (contract: OaContract) => {
    confirmAction({
      title: t('contract.activate'),
      content: t('contract.activateConfirm'),
      okText: t('common.confirm'),
      cancelText: t('common.cancel'),
      onOk: async () => {
        try {
          await transitionOaContract(contract.id, 'activate');
          Toast.success(t('contract.transitioned'));
          refresh();
        } catch (error) {
          showError(error);
        }
      },
    });
  };

  const remove = (contract: OaContract) => {
    confirmDanger({
      title: t('common.delete'),
      content: t('contract.deleteConfirm'),
      okText: t('common.delete'),
      cancelText: t('common.cancel'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteOaContract(contract.id);
          Toast.success(t('contract.deleted'));
          refresh();
        } catch (error) {
          showError(error);
        }
      },
    });
  };

  const openAction = (contract: OaContract, next: 'renew' | 'early-terminate' | 'terminate') => {
    setActionContract(contract);
    setAction(next);
  };

  const columns: ColumnProps<OaContract>[] = [
    { title: t('contract.no'), dataIndex: 'contract_no', width: 150 },
    { title: t('contract.tenant'), dataIndex: 'tenant_name', width: 140 },
    {
      title: t('contract.assets'),
      render: (_: unknown, record: OaContract) => (
        <Space wrap spacing="tight">
          {(record.assets ?? []).map((asset) => {
            const lease = statusByAsset.get(asset.asset_id);
            const released = asset.released_at !== null;
            return (
              <Tag key={asset.id} size="small" color={released ? 'grey' : lease === 'leased' ? 'blue' : lease === 'expiring' ? 'orange' : 'green'}>
                {(asset.asset_code ?? asset.asset_id)}{released ? ` · ${t('contract.released')}` : lease ? ` · ${t(`status.${lease}`)}` : ''}
              </Tag>
            );
          })}
        </Space>
      ),
    },
    {
      title: `${t('contract.start')} - ${t('contract.end')}`,
      width: 210,
      render: (_: unknown, record: OaContract) => `${record.start_date.slice(0, 10)} ~ ${record.end_date.slice(0, 10)}`,
    },
    { title: t('contract.rent'), dataIndex: 'rent_amount', width: 110 },
    {
      title: t('contract.status'),
      width: 115,
      render: (_: unknown, record: OaContract) => <Tag size="small" color={contractColor(record.contract_status)}>{t(`status.${record.contract_status}`)}</Tag>,
    },
    {
      title: t('common.actions'),
      width: 360,
      render: (_: unknown, record: OaContract) => (
        <Space wrap spacing="tight">
          {canUpdate && record.contract_status === 'draft' ? <Button size="small" onClick={() => { setEditing(record); setFormOpen(true); }}>{t('common.edit')}</Button> : null}
          {canTransition && record.contract_status === 'draft' ? <Button size="small" theme="solid" onClick={() => activate(record)}>{t('contract.activate')}</Button> : null}
          {canTransition && record.contract_status === 'active' ? (
            <>
              <Button size="small" onClick={() => openAction(record, 'renew')}>{t('contract.renew')}</Button>
              <Button size="small" onClick={() => openAction(record, 'early-terminate')}>{t('contract.earlyTerminate')}</Button>
              <Button size="small" type="danger" onClick={() => openAction(record, 'terminate')}>{t('contract.terminate')}</Button>
            </>
          ) : null}
          {canDelete && record.contract_status === 'draft' ? <Button size="small" type="danger" onClick={() => remove(record)}>{t('common.delete')}</Button> : null}
        </Space>
      ),
    },
  ];

  return (
    <div>
      <PageHeader
        title={t('contract.title')}
        extra={canCreate ? (
          <Button theme="solid" icon={<IconPlus />} onClick={() => { setEditing(null); setFormOpen(true); }}>
            {t('contract.create')}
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
          value={status}
          onChange={(value) => { setStatus(value as string | undefined); setPage(1); }}
          placeholder={t('contract.status')}
          showClear
          style={{ width: 150 }}
          optionList={[
            { value: 'draft', label: t('status.draft') },
            { value: 'active', label: t('status.active') },
            { value: 'renewed', label: t('status.renewed') },
            { value: 'early_terminated', label: t('status.early_terminated') },
            { value: 'expired', label: t('status.expired') },
            { value: 'terminated', label: t('status.terminated') },
          ]}
        />
        <Button theme="solid" onClick={() => { setKeyword(keywordInput.trim()); setPage(1); }}>{t('common.search')}</Button>
      </Space>
      {listQuery.isError ? (
        <Typography.Text type="danger">{listQuery.error instanceof Error ? listQuery.error.message : 'error'}</Typography.Text>
      ) : null}
      <Table<OaContract>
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
      <ContractFormModal visible={formOpen} contract={editing} onClose={() => setFormOpen(false)} onSaved={refresh} />
      <ContractActionModal contract={actionContract} action={action} onClose={() => { setAction(null); setActionContract(null); }} onDone={refresh} />
    </div>
  );
}
