import { useRef, useState } from 'react';

import { Button, Input, Select, SideSheet, TextArea, Toast, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import {
  createLvxuKnowledgeDocument,
  type LvxuDocumentWrite,
} from '@/api/v1/lvxuKnowledge';
import { AdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { LVXU_CASE_SCOPE, LVXU_STATUTE_SCOPE, type LvxuKnowledgeScope } from '../lvxuDomain';

interface DocumentFormValues {
  scope: LvxuKnowledgeScope;
  title: string;
  source_uri: string;
  content: string;
}

export interface KnowledgeDocumentDrawerProps {
  visible: boolean;
  defaultScope: LvxuKnowledgeScope;
  onClose: () => void;
  onSaved: () => void;
}

const MAX_FILE_BYTES = 2 * 1024 * 1024;

function buildEmptyValues(scope: LvxuKnowledgeScope): DocumentFormValues {
  return { scope, title: '', source_uri: '', content: '' };
}

function readFileBytes(file: File): Promise<ArrayBuffer> {
  if (typeof file.arrayBuffer === 'function') {
    return file.arrayBuffer();
  }
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result instanceof ArrayBuffer ? reader.result : new ArrayBuffer(0));
    reader.onerror = () => reject(reader.error);
    reader.readAsArrayBuffer(file);
  });
}

async function readFileText(file: File): Promise<string> {
  const bytes = await readFileBytes(file);
  return new TextDecoder('utf-8', { fatal: true }).decode(bytes);
}

/** 法规/案卷录入抽屉：正文可粘贴，也可用文本文件一键填入，来源编号由前端为本次录入自动生成。 */
export function KnowledgeDocumentDrawer(props: KnowledgeDocumentDrawerProps) {
  const key = `${props.visible ? 'open' : 'closed'}-${props.defaultScope}`;
  return <DocumentDrawerContent key={key} {...props} />;
}

function DocumentDrawerContent({ visible, defaultScope, onClose, onSaved }: KnowledgeDocumentDrawerProps) {
  const { t } = useTranslation('lvxu');
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const [values, setValues] = useState<DocumentFormValues>(() => buildEmptyValues(defaultScope));
  const [fieldErrors, setFieldErrors] = useState<Record<string, string>>({});
  const [saving, setSaving] = useState(false);
  const [readingFile, setReadingFile] = useState(false);

  const patch = (patchValues: Partial<DocumentFormValues>) => {
    setValues((current) => ({ ...current, ...patchValues }));
    setFieldErrors((current) => {
      const next = { ...current };
      for (const key of Object.keys(patchValues)) {
        delete next[key];
      }
      return next;
    });
  };

  const validate = (): boolean => {
    const errors: Record<string, string> = {};
    if (!values.title.trim()) errors.title = t('knowledgeAdmin.form.required');
    if (!values.content.trim()) errors.content = t('knowledgeAdmin.form.required');
    setFieldErrors(errors);
    return Object.keys(errors).length === 0;
  };

  const handleFile = async (file: File | undefined) => {
    if (!file) {
      return;
    }
    if (file.size > MAX_FILE_BYTES) {
      Toast.error(t('knowledgeAdmin.messages.fileTooLarge'));
      return;
    }
    setReadingFile(true);
    try {
      const content = await readFileText(file);
      patch({ content, title: values.title || file.name.replace(/\.[^.]+$/, '') });
      Toast.success(t('knowledgeAdmin.messages.fileLoaded'));
    } catch {
      Toast.error(t('knowledgeAdmin.messages.fileReadFailed'));
    } finally {
      setReadingFile(false);
      if (fileInputRef.current) {
        fileInputRef.current.value = '';
      }
    }
  };

  const save = async () => {
    if (saving || !validate()) {
      return;
    }
    const body: LvxuDocumentWrite = {
      scope: values.scope,
      source_key: `manual-${crypto.randomUUID()}`,
      title: values.title.trim(),
      source_uri: values.source_uri.trim() || null,
      content: values.content.trim(),
    };
    setSaving(true);
    try {
      await createLvxuKnowledgeDocument(body);
      Toast.success(t('knowledgeAdmin.messages.created'));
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
      Toast.error(adminErrorMessage(error, t('knowledgeAdmin.messages.saveFailed')));
    } finally {
      setSaving(false);
    }
  };

  const renderFieldError = (field: keyof DocumentFormValues) =>
    fieldErrors[field] ? (
      <Typography.Text type="danger" size="small">{fieldErrors[field]}</Typography.Text>
    ) : null;

  return (
    <SideSheet
      visible={visible}
      title={t('knowledgeAdmin.createTitle')}
      width={560}
      onCancel={onClose}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>{t('knowledgeAdmin.form.cancel')}</Button>
          <Button type="primary" theme="solid" loading={saving} onClick={() => void save()}>
            {t('knowledgeAdmin.form.save')}
          </Button>
        </div>
      }
    >
      <div className="flex flex-col gap-4 pb-4">
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('knowledgeAdmin.form.category')}</Typography.Text>
          <Select
            value={values.scope}
            optionList={[
              { value: LVXU_STATUTE_SCOPE, label: t('knowledgeAdmin.categories.statute') },
              { value: LVXU_CASE_SCOPE, label: t('knowledgeAdmin.categories.case') },
            ]}
            onChange={(value) => patch({ scope: value as LvxuKnowledgeScope })}
            style={{ width: '100%' }}
          />
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('knowledgeAdmin.form.title')}</Typography.Text>
          <Input
            value={values.title}
            placeholder={t('knowledgeAdmin.form.titlePlaceholder')}
            showClear
            onChange={(value) => patch({ title: value })}
          />
          {renderFieldError('title')}
        </label>
        <label className="flex flex-col gap-1">
          <Typography.Text strong>{t('knowledgeAdmin.form.sourceUri')}</Typography.Text>
          <Input
            value={values.source_uri}
            placeholder={t('knowledgeAdmin.form.sourceUriPlaceholder')}
            showClear
            onChange={(value) => patch({ source_uri: value })}
          />
          <Typography.Text type="tertiary" size="small">{t('knowledgeAdmin.form.sourceUriHint')}</Typography.Text>
        </label>
        <div className="flex flex-col gap-2 rounded bg-[var(--semi-color-fill-0)] p-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <div>
              <Typography.Text strong>{t('knowledgeAdmin.form.content')}</Typography.Text>
              <div><Typography.Text type="tertiary" size="small">{t('knowledgeAdmin.form.contentHint')}</Typography.Text></div>
            </div>
            <Button size="small" loading={readingFile} onClick={() => fileInputRef.current?.click()}>
              {t('knowledgeAdmin.form.pickFile')}
            </Button>
          </div>
          <input
            ref={fileInputRef}
            type="file"
            accept=".txt,.md,text/plain,text/markdown"
            className="sr-only"
            aria-label={t('knowledgeAdmin.form.fileInput')}
            onChange={(event) => void handleFile(event.target.files?.[0])}
          />
          <TextArea
            value={values.content}
            placeholder={t('knowledgeAdmin.form.contentPlaceholder')}
            autosize={{ minRows: 8, maxRows: 16 }}
            onChange={(value) => patch({ content: value })}
          />
          {renderFieldError('content')}
        </div>
      </div>
    </SideSheet>
  );
}
