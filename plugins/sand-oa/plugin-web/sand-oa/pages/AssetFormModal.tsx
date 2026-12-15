import { useEffect, useRef, useState } from 'react';

import { Button, Form, Modal, Toast } from '@douyinfe/semi-ui';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form/interface';
import { useTranslation } from 'react-i18next';

import { createOaAsset, updateOaAsset, type OaAsset, type OaAssetWrite } from '../api/oa';

interface AssetFormValues {
  asset_code?: string;
  asset_name?: string;
  asset_type?: string;
  spatial_node_id?: string;
  area?: number;
  is_self_use?: boolean;
  remark?: string;
}

export interface AssetFormModalProps {
  visible: boolean;
  asset: OaAsset | null;
  onClose: () => void;
  onSaved: () => void;
}

export function AssetFormModal({ visible, asset, onClose, onSaved }: AssetFormModalProps) {
  const { t } = useTranslation('plugin-sand-oa');
  const formApiRef = useRef<FormApi<AssetFormValues> | null>(null);
  const [saving, setSaving] = useState(false);
  const isEdit = asset !== null;

  useEffect(() => {
    if (!visible) {
      return;
    }
    const api = formApiRef.current;
    api?.reset();
    api?.setValues({
      asset_code: asset?.asset_code ?? '',
      asset_name: asset?.asset_name ?? '',
      asset_type: asset?.asset_type ?? 'room',
      spatial_node_id: asset?.spatial_node_id ?? '',
      area: asset?.area ? Number(asset.area) : undefined,
      is_self_use: asset?.is_self_use ?? false,
      remark: asset?.remark ?? '',
    });
  }, [visible, asset]);

  const submit = async (values: AssetFormValues) => {
    setSaving(true);
    try {
      const body: OaAssetWrite = {
        asset_code: (values.asset_code ?? '').trim(),
        asset_name: (values.asset_name ?? '').trim(),
        asset_type: values.asset_type ?? 'room',
        spatial_node_id: values.spatial_node_id?.trim() ? values.spatial_node_id.trim() : null,
        area: values.area === undefined || values.area === null ? null : String(values.area),
        is_self_use: values.is_self_use === true,
        remark: values.remark?.trim() || null,
      };
      if (isEdit) {
        await updateOaAsset(asset.id, body);
      } else {
        await createOaAsset(body);
      }
      Toast.success(t('asset.saved'));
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
      title={isEdit ? t('asset.edit') : t('asset.create')}
      onCancel={onClose}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>{t('common.cancel')}</Button>
          <Button theme="solid" loading={saving} onClick={() => formApiRef.current?.submitForm()}>{t('common.save')}</Button>
        </div>
      }
    >
      <Form<AssetFormValues>
        getFormApi={(api) => {
          formApiRef.current = api;
        }}
        onSubmit={submit}
        labelPosition="top"
      >
        <Form.Input field="asset_code" label={t('asset.code')} rules={[{ required: true, message: t('validation.required') }]} maxLength={64} showClear />
        <Form.Input field="asset_name" label={t('asset.name')} rules={[{ required: true, message: t('validation.required') }]} maxLength={128} showClear />
        <Form.Select
          field="asset_type"
          label={t('asset.type')}
          optionList={[
            { value: 'room', label: t('asset.room') },
            { value: 'shop', label: t('asset.shop') },
            { value: 'office', label: t('asset.office') },
            { value: 'parking', label: t('asset.parking') },
            { value: 'other', label: t('asset.other') },
          ]}
          rules={[{ required: true, message: t('validation.required') }]}
        />
        <Form.Input field="spatial_node_id" label={t('asset.node')} rules={[{ pattern: /^\d{1,19}$/, message: t('validation.nodeInvalid') }]} maxLength={19} showClear />
        <Form.InputNumber field="area" label={t('asset.area')} min={0} precision={2} />
        <Form.Switch field="is_self_use" label={t('asset.selfUse')} />
        <Form.TextArea field="remark" label={t('asset.remark')} maxLength={500} autosize={{ minRows: 2, maxRows: 4 }} />
      </Form>
    </Modal>
  );
}
