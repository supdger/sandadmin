import { useEffect, useRef, useState } from 'react';

import { Button, Form, Modal, Toast } from '@douyinfe/semi-ui';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form/interface';
import { useTranslation } from 'react-i18next';

import { overrideOaLeaseStatus, type OaAsset, type OaLeaseStatus } from '../api/oa';

interface LeaseStatusValues {
  lease_status?: string;
  reason?: string;
}

export interface LeaseStatusModalProps {
  asset: OaAsset | null;
  onClose: () => void;
  onSaved: () => void;
}

export function LeaseStatusModal({ asset, onClose, onSaved }: LeaseStatusModalProps) {
  const { t } = useTranslation('plugin-sand-oa');
  const formApiRef = useRef<FormApi<LeaseStatusValues> | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!asset) {
      return;
    }
    formApiRef.current?.reset();
    formApiRef.current?.setValues({
      lease_status: asset.manual_lease_status ?? '',
      reason: asset.manual_status_reason ?? '',
    });
  }, [asset]);

  const submit = async (values: LeaseStatusValues) => {
    if (!asset) {
      return;
    }
    const reason = (values.reason ?? '').trim();
    if (!reason) {
      Toast.error(t('validation.reasonRequired'));
      return;
    }
    setSaving(true);
    try {
      const status = values.lease_status === '' ? null : (values.lease_status as OaLeaseStatus);
      await overrideOaLeaseStatus(asset.id, status, reason);
      Toast.success(t('asset.adjusted'));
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
      visible={asset !== null}
      title={t('asset.manualAdjust')}
      onCancel={onClose}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>{t('common.cancel')}</Button>
          <Button theme="solid" loading={saving} onClick={() => formApiRef.current?.submitForm()}>{t('common.confirm')}</Button>
        </div>
      }
    >
      <Form<LeaseStatusValues>
        getFormApi={(api) => {
          formApiRef.current = api;
        }}
        onSubmit={submit}
        labelPosition="top"
      >
        <Form.Select
          field="lease_status"
          label={t('asset.leaseStatus')}
          showClear
          placeholder={t('asset.restoreAuto')}
          optionList={[
            { value: 'vacant', label: t('status.vacant') },
            { value: 'leased', label: t('status.leased') },
            { value: 'expiring', label: t('status.expiring') },
            { value: 'self_use', label: t('status.self_use') },
            { value: 'maintenance', label: t('status.maintenance') },
          ]}
        />
        <Form.TextArea field="reason" label={t('common.reason')} rules={[{ required: true, message: t('validation.reasonRequired') }]} maxLength={500} autosize={{ minRows: 2, maxRows: 4 }} />
      </Form>
    </Modal>
  );
}
