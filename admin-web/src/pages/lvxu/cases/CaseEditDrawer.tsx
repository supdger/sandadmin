import { useState } from 'react';

import { Button, Input, Select, SideSheet, TextArea, Toast, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import {
  createLvxuCase,
  updateLvxuCase,
  type LvxuCase,
  type LvxuCaseWrite,
} from '@/api/v1/lvxuCases';
import { AdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { LVXU_CASE_STAGES } from '../lvxuDomain';

interface CaseFormValues {
  case_no: string;
  title: string;
  party_name: string;
  cause: string;
  stage: string;
  next_deadline_time: string;
  summary: string;
}

export interface CaseEditDrawerProps {
  visible: boolean;
  caseItem: LvxuCase | null;
  onClose: () => void;
  onSaved: () => void;
}

const EMPTY_VALUES: CaseFormValues = {
  case_no: '',
  title: '',
  party_name: '',
  cause: '',
  stage: 'intake',
  next_deadline_time: '',
  summary: '',
};

function pad(value: number): string {
  return String(value).padStart(2, '0');
}

function toInputTime(time: string | null | undefined): string {
  if (!time) {
    return '';
  }
  const date = new Date(time);
  if (Number.isNaN(date.getTime())) {
    return '';
  }
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function toApiTime(value: string): string | null {
  if (!value) {
    return null;
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

function resolveDeadlineTime(value: string, originalTime: string | null | undefined): string | null {
  if (!value) {
    return null;
  }
  if (originalTime && value === toInputTime(originalTime)) {
    return originalTime;
  }
  return toApiTime(value);
}

function buildInitialValues(caseItem: LvxuCase | null): CaseFormValues {
  if (!caseItem) {
    return EMPTY_VALUES;
  }
  return {
    case_no: caseItem.case_no,
    title: caseItem.title,
    party_name: caseItem.party_name,
    cause: caseItem.cause,
    stage: caseItem.stage || 'intake',
    next_deadline_time: toInputTime(caseItem.next_deadline_time),
    summary: caseItem.summary ?? '',
  };
}

function hasRequiredText(value: string): boolean {
  return value.trim().length > 0;
}

/** 新建/编辑共用抽屉：只保留办案必需字段，摘要折叠成多行输入避免长表单。 */
export function CaseEditDrawer(props: CaseEditDrawerProps) {
  const key = `${props.visible ? 'open' : 'closed'}-${props.caseItem?.id ?? 'new'}`;
  return <CaseDrawerContent key={key} {...props} />;
}

function CaseDrawerContent({ visible, caseItem, onClose, onSaved }: CaseEditDrawerProps) {
  const { t } = useTranslation('lvxu');
  const [values, setValues] = useState<CaseFormValues>(() => buildInitialValues(caseItem));
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const isEdit = caseItem !== null;

  const patch = (patchValues: Partial<CaseFormValues>) => {
    setValues((current) => ({ ...current, ...patchValues }));
    const keys = Object.keys(patchValues);
    if (keys.length > 0) {
      setFieldErrors((current) => {
        const next = { ...current };
        for (const key of keys) {
          delete next[key];
        }
        return next;
      });
    }
  };

  const validate = (): boolean => {
    const errors: Record<string, string> = {};
    if (!hasRequiredText(values.case_no)) errors.case_no = t('cases.form.required');
    if (!hasRequiredText(values.title)) errors.title = t('cases.form.required');
    if (!hasRequiredText(values.party_name)) errors.party_name = t('cases.form.required');
    if (!hasRequiredText(values.cause)) errors.cause = t('cases.form.required');
    if (!hasRequiredText(values.stage)) errors.stage = t('cases.form.required');
    setFieldErrors(errors);
    return Object.keys(errors).length === 0;
  };

  const save = async () => {
    if (saving || !validate()) {
      return;
    }
    const body: LvxuCaseWrite = {
      case_no: values.case_no.trim(),
      title: values.title.trim(),
      party_name: values.party_name.trim(),
      cause: values.cause.trim(),
      stage: values.stage,
      next_deadline_time: resolveDeadlineTime(values.next_deadline_time, caseItem?.next_deadline_time),
      summary: values.summary.trim(),
    };
    setSaving(true);
    try {
      if (isEdit) {
        await updateLvxuCase(caseItem.id, body);
      } else {
        await createLvxuCase(body);
      }
      Toast.success(isEdit ? t('cases.messages.updated') : t('cases.messages.created'));
      onSaved();
      onClose();
    } catch (error) {
      if (error instanceof AdminApiError && error.fields) {
        const nextErrors: Record<string, string> = {};
        for (const [field, messages] of Object.entries(error.fields)) {
          if (messages[0]) {
            nextErrors[field] = messages[0];
          }
        }
        setFieldErrors(nextErrors);
      }
      Toast.error(adminErrorMessage(error, t('cases.messages.saveFailed')));
    } finally {
      setSaving(false);
    }
  };

  const renderFieldError = (field: keyof CaseFormValues) =>
    fieldErrors[field] ? (
      <Typography.Text type="danger" size="small">{fieldErrors[field]}</Typography.Text>
    ) : null;

  const stageOptions: { value: string; label: string }[] = LVXU_CASE_STAGES.map((stage) => ({
    value: stage,
    label: t(`cases.stages.${stage}`),
  }));
  if (values.stage && !stageOptions.some((option) => option.value === values.stage)) {
    stageOptions.push({ value: values.stage, label: caseItem?.stage_label || values.stage });
  }

  return (
    <SideSheet
      visible={visible}
      title={isEdit ? t('cases.editTitle') : t('cases.createTitle')}
      width={520}
      onCancel={onClose}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>{t('cases.form.cancel')}</Button>
          <Button theme="solid" type="primary" loading={saving} onClick={() => void save()}>
            {t('cases.form.save')}
          </Button>
        </div>
      }
    >
      <div className="flex flex-col gap-4 pb-4">
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.caseNo')}</Typography.Text>
          <Input
            value={values.case_no}
            placeholder={t('cases.form.caseNoPlaceholder')}
            onChange={(value) => patch({ case_no: value })}
            showClear
          />
          {renderFieldError('case_no')}
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.title')}</Typography.Text>
          <Input
            value={values.title}
            placeholder={t('cases.form.titlePlaceholder')}
            onChange={(value) => patch({ title: value })}
            showClear
          />
          {renderFieldError('title')}
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.partyName')}</Typography.Text>
          <Input
            value={values.party_name}
            placeholder={t('cases.form.partyNamePlaceholder')}
            onChange={(value) => patch({ party_name: value })}
            showClear
          />
          {renderFieldError('party_name')}
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.cause')}</Typography.Text>
          <Input
            value={values.cause}
            placeholder={t('cases.form.causePlaceholder')}
            onChange={(value) => patch({ cause: value })}
            showClear
          />
          {renderFieldError('cause')}
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.stage')}</Typography.Text>
          <Select
            value={values.stage}
            optionList={stageOptions}
            onChange={(value) => patch({ stage: String(value) })}
            style={{ width: '100%' }}
          />
          {renderFieldError('stage')}
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.deadline')}</Typography.Text>
          <Input
            type="datetime-local"
            value={values.next_deadline_time}
            onChange={(value) => patch({ next_deadline_time: value })}
          />
          <Typography.Text type="tertiary" size="small">{t('cases.form.deadlineHint')}</Typography.Text>
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('cases.form.summary')}</Typography.Text>
          <TextArea
            value={values.summary}
            placeholder={t('cases.form.summaryPlaceholder')}
            autosize={{ minRows: 4, maxRows: 8 }}
            onChange={(value) => patch({ summary: value })}
          />
        </label>
      </div>
    </SideSheet>
  );
}
