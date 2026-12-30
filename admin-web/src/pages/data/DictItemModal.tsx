import { useState } from 'react';

import { Input, Modal, Switch, Toast, Typography } from '@douyinfe/semi-ui';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  createDictItem,
  updateDictItem,
  type DictItem,
  type DictItemWrite,
} from '@/api/v1/dict';
import { FIELD_NAME_WIDTH } from '@/components/fieldWidth';
import { useFormIdempotencyKey } from '@/hooks/useFormIdempotencyKey';
import { adminErrorMessage } from '@/lib/adminError';
import { isAdminApiError } from '@/lib/adminClient';

const ITEM_VALUE_PATTERN = /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,63}$/;

/** 8 个预设色；null 表示「默认」色。 */
const DICT_COLORS = [
  '#3491FA',
  '#13C2C2',
  '#52C41A',
  '#7B61FF',
  '#F77234',
  '#D83931',
  '#C7A252',
  '#8C8C8C',
] as const;

export interface DictItemModalProps {
  visible: boolean;
  typeId: string;
  /** null 表示新建；否则编辑该选项。 */
  item: DictItem | null;
  onClose: () => void;
  onSaved: () => void;
}

function toWrite(
  label: string,
  value: string | undefined,
  color: string | null,
  isDefault: boolean,
  available: boolean,
): DictItemWrite {
  return {
    label,
    value,
    color,
    is_default: isDefault,
    status: available ? 'enabled' : 'disabled',
  };
}

/** 选项的新建/编辑弹窗。 */
export function DictItemModal({
  visible,
  typeId,
  item,
  onClose,
  onSaved,
}: DictItemModalProps) {
  const { t } = useTranslation('dict');
  const queryClient = useQueryClient();
  const [label, setLabel] = useState(item?.label ?? '');
  const [value, setValue] = useState(item?.value ?? '');
  const [color, setColor] = useState<string | null>(item?.color ?? null);
  const [isDefault, setIsDefault] = useState(item?.is_default ?? false);
  const [available, setAvailable] = useState(item?.status !== 'disabled');
  const [labelError, setLabelError] = useState<string | null>(null);
  const [valueError, setValueError] = useState<string | null>(null);

  const editing = item !== null;
  const submitKey = useFormIdempotencyKey(visible && !editing);

  const save = useMutation({
    mutationFn: async () => {
      const trimmedValue = value.trim();
      const body = toWrite(
        label.trim(),
        editing || !trimmedValue ? undefined : trimmedValue,
        color,
        isDefault,
        available,
      );
      const saved = editing
        ? await updateDictItem(item.id, body)
        : await createDictItem(typeId, body, submitKey);
      return saved;
    },
    onSuccess: async (saved) => {
      Toast.success(
        t(editing ? 'itemModal.saved' : 'confirm.added', { name: saved.label }),
      );
      await queryClient.invalidateQueries({ queryKey: ['dict'] });
      onSaved();
      onClose();
    },
    onError: (error) => {
      if (isAdminApiError(error)) {
        setLabelError(error.fields?.label?.[0] ?? null);
        setValueError(error.fields?.value?.[0] ?? null);
      }
      Toast.error(adminErrorMessage(error, t('itemModal.saveFailed')));
    },
  });

  const handleSubmit = () => {
    if (save.isPending) {
      return;
    }
    const trimmed = label.trim();
    if (!trimmed) {
      setLabelError(t('itemModal.labelRequired'));
      return;
    }
    const trimmedValue = value.trim();
    if (!editing && trimmedValue && !ITEM_VALUE_PATTERN.test(trimmedValue)) {
      setValueError(t('itemModal.valueInvalid'));
      return;
    }
    setLabelError(null);
    setValueError(null);
    save.mutate();
  };

  return (
    <Modal
      visible={visible}
      title={t(editing ? 'itemModal.editTitle' : 'itemModal.addTitle')}
      size="small"
      onCancel={onClose}
      onOk={handleSubmit}
      okText={t('itemModal.save')}
      cancelText={t('cancel')}
      confirmLoading={save.isPending}
      closable
    >
      <div className="flex flex-col gap-4 pt-2">
        <div className="flex flex-col gap-1">
          <Typography.Text strong>
            {t('itemModal.label')}
            <Typography.Text type="danger"> *</Typography.Text>
          </Typography.Text>
          <Input
            style={{ width: FIELD_NAME_WIDTH }}
            value={label}
            maxLength={20}
            showClear
            placeholder={t('itemModal.labelPlaceholder')}
            onChange={(v) => {
              setLabel(v);
              if (labelError) setLabelError(null);
            }}
          />
          {labelError ? (
            <Typography.Text type="danger" size="small">
              {labelError}
            </Typography.Text>
          ) : null}
        </div>

        <div className="flex flex-col gap-1">
          <Typography.Text strong>{t('itemModal.value')}</Typography.Text>
          <Input
            style={{ width: FIELD_NAME_WIDTH }}
            value={value}
            maxLength={64}
            showClear={!editing}
            disabled={editing}
            placeholder={t(editing ? 'itemModal.valueLockedPlaceholder' : 'itemModal.valuePlaceholder')}
            onChange={(v) => {
              setValue(v);
              if (valueError) setValueError(null);
            }}
          />
          {valueError ? (
            <Typography.Text type="danger" size="small">
              {valueError}
            </Typography.Text>
          ) : (
            <Typography.Text type="tertiary" size="small">
              {t(editing ? 'itemModal.valueLockedHint' : 'itemModal.valueHint')}
            </Typography.Text>
          )}
        </div>

        <div className="flex flex-col gap-1">
          <Typography.Text strong>{t('itemModal.color')}</Typography.Text>
          <div className="flex flex-wrap items-center gap-2">
            <button
              type="button"
              aria-label={t('itemModal.colorDefault')}
              title={t('itemModal.colorDefault')}
              className={`h-6 w-6 rounded-full border ${
                color === null ? 'border-[var(--semi-color-primary)] ring-2 ring-[var(--semi-color-primary-light-default)]' : 'border-[var(--semi-color-border)]'
              }`}
              style={{ background: 'var(--semi-color-bg-1)' }}
              onClick={() => setColor(null)}
            />
            {DICT_COLORS.map((c) => (
              <button
                key={c}
                type="button"
                aria-label={c}
                title={c}
                className={`h-6 w-6 rounded-full border ${
                  color === c
                    ? 'border-transparent ring-2 ring-[var(--semi-color-primary)]'
                    : 'border-transparent'
                }`}
                style={{ background: c }}
                onClick={() => setColor(c)}
              />
            ))}
          </div>
        </div>

        <div className="flex flex-col items-start gap-1">
          <Typography.Text strong>{t('itemModal.isDefault')}</Typography.Text>
          <Switch checked={isDefault} onChange={setIsDefault} />
          <Typography.Text type="tertiary" size="small">
            {t('itemModal.isDefaultHint')}
          </Typography.Text>
        </div>

        <div className="flex flex-col items-start gap-1">
          <Typography.Text strong>{t('itemModal.available')}</Typography.Text>
          <Switch checked={available} onChange={setAvailable} aria-label={t('itemModal.available')} />
        </div>
      </div>
    </Modal>
  );
}
