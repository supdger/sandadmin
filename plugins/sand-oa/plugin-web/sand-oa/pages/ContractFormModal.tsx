import { useEffect, useRef, useState } from 'react';

import { Button, Form, Modal, Toast } from '@douyinfe/semi-ui';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form/interface';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import { createOaContract, listOaAssets, updateOaContract, type OaContract, type OaContractWrite } from '../api/oa';

interface ContractFormValues {
  contract_no?: string;
  tenant_name?: string;
  tenant_contact?: string;
  start_date?: string;
  end_date?: string;
  rent_amount?: number;
  deposit_amount?: number;
  asset_ids?: string[];
  remark?: string;
}

export interface ContractFormModalProps {
  visible: boolean;
  contract: OaContract | null;
  onClose: () => void;
  onSaved: () => void;
}

export function ContractFormModal({ visible, contract, onClose, onSaved }: ContractFormModalProps) {
  const { t } = useTranslation('plugin-sand-oa');
  const formApiRef = useRef<FormApi<ContractFormValues> | null>(null);
  const [saving, setSaving] = useState(false);
  const isEdit = contract !== null;
  const assetsQuery = useQuery({
    queryKey: ['sand-oa', 'asset-options'],
    queryFn: async () => {
      const first = await listOaAssets({ asset_type: 'room', page: 1, page_size: 100 });
      const items = [...first.items];
      const pages = Math.ceil(first.total / first.page_size);
      for (let page = 2; page <= pages; page += 1) {
        const next = await listOaAssets({ asset_type: 'room', page, page_size: 100 });
        items.push(...next.items);
      }
      return { ...first, items };
    },
  });

  useEffect(() => {
    if (!visible) {
      return;
    }
    const api = formApiRef.current;
    api?.reset();
    api?.setValues({
      contract_no: contract?.contract_no ?? '',
      tenant_name: contract?.tenant_name ?? '',
      tenant_contact: contract?.tenant_contact ?? '',
      start_date: contract?.start_date?.slice(0, 10) ?? '',
      end_date: contract?.end_date?.slice(0, 10) ?? '',
      rent_amount: contract ? Number(contract.rent_amount) : 0,
      deposit_amount: contract ? Number(contract.deposit_amount) : 0,
      asset_ids: contract?.assets?.filter((item) => !item.released_at).map((item) => item.asset_id) ?? [],
      remark: contract?.remark ?? '',
    });
  }, [visible, contract]);

  const submit = async (values: ContractFormValues) => {
    const assetIds = values.asset_ids ?? [];
    if (assetIds.length === 0) {
      Toast.error(t('validation.assetsRequired'));
      return;
    }
    setSaving(true);
    try {
      const body: OaContractWrite = {
        contract_no: (values.contract_no ?? '').trim(),
        tenant_name: (values.tenant_name ?? '').trim(),
        tenant_contact: values.tenant_contact?.trim() || null,
        start_date: values.start_date ?? '',
        end_date: values.end_date ?? '',
        rent_amount: String(values.rent_amount ?? 0),
        deposit_amount: String(values.deposit_amount ?? 0),
        asset_ids: assetIds,
        remark: values.remark?.trim() || null,
      };
      if (isEdit) {
        await updateOaContract(contract.id, body);
      } else {
        await createOaContract(body);
      }
      Toast.success(t('contract.saved'));
      onSaved();
      onClose();
    } catch (error) {
      Toast.error(error instanceof Error ? error.message : t('validation.required'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <Modal
      visible={visible}
      title={isEdit ? t('contract.edit') : t('contract.create')}
      onCancel={onClose}
      width={720}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>{t('common.cancel')}</Button>
          <Button theme="solid" loading={saving} onClick={() => formApiRef.current?.submitForm()}>{t('common.save')}</Button>
        </div>
      }
    >
      <Form<ContractFormValues>
        getFormApi={(api) => {
          formApiRef.current = api;
        }}
        onSubmit={submit}
        labelPosition="top"
      >
        <div className="grid grid-cols-2 gap-3">
          <Form.Input field="contract_no" label={t('contract.no')} rules={[{ required: true, message: t('validation.required') }]} maxLength={64} />
          <Form.Input field="tenant_name" label={t('contract.tenant')} rules={[{ required: true, message: t('validation.required') }]} maxLength={128} />
          <Form.Input field="tenant_contact" label={t('contract.contact')} maxLength={128} />
          <Form.Input field="start_date" type="date" label={t('contract.start')} rules={[{ required: true, message: t('validation.required') }]} />
          <Form.Input field="end_date" type="date" label={t('contract.end')} rules={[{ required: true, message: t('validation.required') }]} />
          <Form.InputNumber field="rent_amount" label={t('contract.rent')} min={0} precision={2} />
          <Form.InputNumber field="deposit_amount" label={t('contract.deposit')} min={0} precision={2} />
        </div>
        <Form.Select
          field="asset_ids"
          label={t('contract.assets')}
          multiple
          filter
          rules={[{ required: true, message: t('validation.assetsRequired') }]}
          optionList={(assetsQuery.data?.items ?? []).filter((asset) => asset.spatial_node_id !== null).map((asset) => ({
            value: asset.id,
            label: `${asset.asset_code} · ${asset.asset_name}`,
          }))}
        />
        <Form.TextArea field="remark" label={t('asset.remark')} maxLength={500} autosize={{ minRows: 2, maxRows: 4 }} />
      </Form>
    </Modal>
  );
}
