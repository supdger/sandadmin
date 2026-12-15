import { useEffect, useRef, useState } from 'react';

import { Button, Form, Modal, Toast } from '@douyinfe/semi-ui';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form/interface';
import { useTranslation } from 'react-i18next';

import { transitionOaContract, type OaContract } from '../api/oa';

interface ActionValues {
  reason?: string;
  start_date?: string;
  end_date?: string;
  rent_amount?: number;
  deposit_amount?: number;
  asset_ids?: string[];
}

export interface ContractActionModalProps {
  contract: OaContract | null;
  action: 'renew' | 'early-terminate' | 'terminate' | null;
  onClose: () => void;
  onDone: () => void;
}

export function ContractActionModal({ contract, action, onClose, onDone }: ContractActionModalProps) {
  const { t } = useTranslation('plugin-sand-oa');
  const formApiRef = useRef<FormApi<ActionValues> | null>(null);
  const [saving, setSaving] = useState(false);

  useEffect(() => {
    if (!contract || !action) {
      return;
    }
    const nextStart = contract.end_date ? addDays(contract.end_date.slice(0, 10), 1) : '';
    formApiRef.current?.reset();
    formApiRef.current?.setValues({
      start_date: nextStart,
      end_date: nextStart ? addYears(nextStart, 1) : '',
      rent_amount: Number(contract.rent_amount),
      deposit_amount: Number(contract.deposit_amount),
      asset_ids: [],
      reason: '',
    });
  }, [contract, action]);

  const submit = async (values: ActionValues) => {
    if (!contract || !action) {
      return;
    }
    setSaving(true);
    try {
      const body: Record<string, unknown> = action === 'renew'
        ? {
            start_date: values.start_date,
            end_date: values.end_date,
            rent_amount: String(values.rent_amount ?? contract.rent_amount),
            deposit_amount: String(values.deposit_amount ?? contract.deposit_amount),
          }
        : {
            reason: values.reason?.trim() ?? '',
            asset_ids: action === 'early-terminate' ? values.asset_ids ?? [] : [],
          };
      await transitionOaContract(contract.id, action, body);
      Toast.success(t('contract.transitioned'));
      onDone();
      onClose();
    } catch (error) {
      Toast.error(error instanceof Error ? error.message : t('validation.required'));
    } finally {
      setSaving(false);
    }
  };

  const title = action === 'renew' ? t('contract.renewTitle') : action === 'early-terminate' ? t('contract.earlyTerminate') : t('contract.terminate');

  return (
    <Modal
      visible={contract !== null && action !== null}
      title={title}
      onCancel={onClose}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>{t('common.cancel')}</Button>
          <Button theme="solid" loading={saving} onClick={() => formApiRef.current?.submitForm()}>{t('common.confirm')}</Button>
        </div>
      }
    >
      <Form<ActionValues>
        getFormApi={(api) => {
          formApiRef.current = api;
        }}
        onSubmit={submit}
        labelPosition="top"
      >
        {action === 'renew' ? (
          <div className="grid grid-cols-2 gap-3">
            <Form.Input field="start_date" type="date" label={t('contract.start')} rules={[{ required: true, message: t('validation.required') }]} />
            <Form.Input field="end_date" type="date" label={t('contract.end')} rules={[{ required: true, message: t('validation.required') }]} />
            <Form.InputNumber field="rent_amount" label={t('contract.rent')} min={0} precision={2} />
            <Form.InputNumber field="deposit_amount" label={t('contract.deposit')} min={0} precision={2} />
          </div>
        ) : (
          <>
            {action === 'early-terminate' ? (
              <Form.Select
                field="asset_ids"
                label={t('contract.assets')}
                multiple
                filter
                helpText={t('contract.partialRooms')}
                optionList={(contract?.assets ?? []).filter((item) => !item.released_at).map((item) => ({
                  value: item.asset_id,
                  label: `${item.asset_code ?? item.asset_id} · ${item.asset_name ?? ''}`,
                }))}
              />
            ) : null}
            <Form.TextArea field="reason" label={t('common.reason')} rules={[{ required: true, message: t('validation.reasonRequired') }]} maxLength={500} autosize={{ minRows: 2, maxRows: 4 }} />
          </>
        )}
      </Form>
    </Modal>
  );
}

function addDays(date: string, days: number): string {
  const value = new Date(`${date}T00:00:00Z`);
  value.setUTCDate(value.getUTCDate() + days);
  return value.toISOString().slice(0, 10);
}

function addYears(date: string, years: number): string {
  const value = new Date(`${date}T00:00:00Z`);
  value.setUTCFullYear(value.getUTCFullYear() + years);
  value.setUTCDate(value.getUTCDate() - 1);
  return value.toISOString().slice(0, 10);
}
