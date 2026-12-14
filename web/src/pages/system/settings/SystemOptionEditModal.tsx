import { useState } from 'react';

import { Button, Input, InputNumber, Modal, Select, Switch, TextArea, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { SystemOption, SystemOptionType, SystemOptionWrite } from '@/api/v1/systemOptions';

const KEY_PATTERN = /^[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+$/;

interface Draft {
  key: string;
  label: string;
  group: SystemOption['group'];
  value_type: SystemOptionType;
  textValue: string;
  numberValue: number;
  booleanValue: boolean;
  choiceValue: string;
  choicesText: string;
  description: string;
}

function draftOf(option: SystemOption | null): Draft {
  if (!option) {
    return {
      key: '',
      label: '',
      group: 'task',
      value_type: 'text',
      textValue: '',
      numberValue: 0,
      booleanValue: false,
      choiceValue: '',
      choicesText: '',
      description: '',
    };
  }
  return {
    key: option.key,
    label: option.label,
    group: option.group,
    value_type: option.value_type,
    textValue: option.value_type === 'text' ? String(option.value) : '',
    numberValue: option.value_type === 'number' ? Number(option.value) : 0,
    booleanValue: option.value_type === 'boolean' ? option.value === true : false,
    choiceValue: option.value_type === 'choice' ? String(option.value) : '',
    choicesText: option.choices.join('\n'),
    description: option.description ?? '',
  };
}

function valueOf(draft: Draft): string | number | boolean {
  if (draft.value_type === 'number') return draft.numberValue;
  if (draft.value_type === 'boolean') return draft.booleanValue;
  if (draft.value_type === 'choice') return draft.choiceValue;
  return draft.textValue;
}

function choicesOf(text: string): string[] {
  return [...new Set(text.split(/[\n,，]/).map((item) => item.trim()).filter(Boolean))];
}

export interface SystemOptionEditModalProps {
  open: boolean;
  option: SystemOption | null;
  saving: boolean;
  serverError?: string | null;
  onCancel: () => void;
  onSubmit: (values: SystemOptionWrite) => void;
}

/** 配置项编辑弹窗：类型切换后立即换成对应输入控件，并在本地先做完整校验。 */
export function SystemOptionEditModal({ open, option, saving, serverError, onCancel, onSubmit }: SystemOptionEditModalProps) {
  const { t } = useTranslation('systemSettings');
  const [draft, setDraft] = useState<Draft>(() => draftOf(option));
  const [errors, setErrors] = useState<Record<string, string>>({});

  const patch = (values: Partial<Draft>) => {
    setDraft((current) => ({ ...current, ...values }));
    setErrors((current) => {
      const next = { ...current };
      for (const key of Object.keys(values)) {
        delete next[key];
      }
      return next;
    });
  };

  const changeType = (valueType: SystemOptionType) => {
    patch({
      value_type: valueType,
      textValue: valueType === 'text' ? draft.textValue : '',
      numberValue: valueType === 'number' ? draft.numberValue : 0,
      booleanValue: valueType === 'boolean' ? draft.booleanValue : false,
      choiceValue: valueType === 'choice' ? (choicesOf(draft.choicesText)[0] ?? '') : '',
    });
  };

  const validate = (): boolean => {
    const next: Record<string, string> = {};
    if (!KEY_PATTERN.test(draft.key.trim())) next.key = t('options.errors.key');
    if (!draft.label.trim()) next.label = t('options.errors.label');
    if (draft.value_type === 'text' && !draft.textValue.trim()) next.value = t('options.errors.value');
    if (draft.value_type === 'choice') {
      const choices = choicesOf(draft.choicesText);
      if (choices.length === 0) next.choicesText = t('options.errors.choices');
      else if (!choices.includes(draft.choiceValue)) next.value = t('options.errors.choiceValue');
    }
    setErrors(next);
    return Object.keys(next).length === 0;
  };

  const submit = () => {
    if (!validate()) return;
    onSubmit({
      key: draft.key.trim(),
      label: draft.label.trim(),
      group: draft.group,
      value_type: draft.value_type,
      value: valueOf(draft),
      choices: choicesOf(draft.choicesText),
      description: draft.description.trim() || null,
    });
  };

  const choiceOptions = choicesOf(draft.choicesText).map((choice) => ({ label: choice, value: choice }));
  const locked = option?.is_system === true;

  return (
    <Modal
      title={option ? t('options.editTitle') : t('options.createTitle')}
      visible={open}
      onCancel={onCancel}
      width={560}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onCancel}>{t('common:actions.cancel')}</Button>
          <Button theme="solid" type="primary" loading={saving} onClick={submit}>
            {t('options.save')}
          </Button>
        </div>
      }
    >
      <div className="flex flex-col gap-4">
        {serverError ? <Typography.Text type="danger">{serverError}</Typography.Text> : null}
        <div>
          <Typography.Text strong>{t('options.fields.key')}</Typography.Text>
          <Input
            value={draft.key}
            disabled={locked}
            placeholder={t('options.placeholders.key')}
            onChange={(value) => patch({ key: value })}
          />
          {errors.key ? <Typography.Text type="danger" size="small">{errors.key}</Typography.Text> : null}
        </div>
        <div>
          <Typography.Text strong>{t('options.fields.label')}</Typography.Text>
          <Input value={draft.label} placeholder={t('options.placeholders.label')} onChange={(value) => patch({ label: value })} />
          {errors.label ? <Typography.Text type="danger" size="small">{errors.label}</Typography.Text> : null}
        </div>
        <div className="grid grid-cols-2 gap-3">
          <div>
            <Typography.Text strong>{t('options.fields.group')}</Typography.Text>
            <Select
              className="w-full"
              value={draft.group}
              disabled={locked}
              optionList={(['security', 'file', 'notification', 'task'] as const).map((group) => ({
                label: t(`options.groups.${group}`),
                value: group,
              }))}
              onChange={(value) => patch({ group: value as SystemOption['group'] })}
            />
          </div>
          <div>
            <Typography.Text strong>{t('options.fields.type')}</Typography.Text>
            <Select
              className="w-full"
              value={draft.value_type}
              disabled={locked}
              optionList={(['text', 'number', 'boolean', 'choice'] as const).map((type) => ({
                label: t(`options.types.${type}`),
                value: type,
              }))}
              onChange={(value) => changeType(value as SystemOptionType)}
            />
          </div>
        </div>
        {draft.value_type === 'choice' ? (
          <div>
            <Typography.Text strong>{t('options.fields.choices')}</Typography.Text>
            <TextArea
              value={draft.choicesText}
              autosize={{ minRows: 2, maxRows: 5 }}
              placeholder={t('options.placeholders.choices')}
              onChange={(value) => patch({ choicesText: value })}
            />
            {errors.choicesText ? <Typography.Text type="danger" size="small">{errors.choicesText}</Typography.Text> : null}
          </div>
        ) : null}
        <div>
          <Typography.Text strong>{t('options.fields.value')}</Typography.Text>
          {draft.value_type === 'number' ? (
            <InputNumber className="w-full" value={draft.numberValue} onChange={(value) => patch({ numberValue: Number(value ?? 0) })} />
          ) : draft.value_type === 'boolean' ? (
            <div className="pt-1">
              <Switch checked={draft.booleanValue} onChange={(checked) => patch({ booleanValue: checked })} />
            </div>
          ) : draft.value_type === 'choice' ? (
            <Select
              className="w-full"
              value={draft.choiceValue || undefined}
              placeholder={t('options.placeholders.choiceValue')}
              optionList={choiceOptions}
              onChange={(value) => patch({ choiceValue: String(value ?? '') })}
            />
          ) : (
            <Input value={draft.textValue} placeholder={t('options.placeholders.value')} onChange={(value) => patch({ textValue: value })} />
          )}
          {errors.value ? <Typography.Text type="danger" size="small">{errors.value}</Typography.Text> : null}
        </div>
        <div>
          <Typography.Text strong>{t('options.fields.description')}</Typography.Text>
          <TextArea
            value={draft.description}
            autosize={{ minRows: 2, maxRows: 4 }}
            placeholder={t('options.placeholders.description')}
            onChange={(value) => patch({ description: value })}
          />
        </div>
      </div>
    </Modal>
  );
}
