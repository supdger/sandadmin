import { useEffect, useRef, useState } from 'react';

import { Banner, Button, Form, Modal, Toast, Typography } from '@douyinfe/semi-ui';
import type { FormApi } from '@douyinfe/semi-ui/lib/es/form/interface';
import { useTranslation } from 'react-i18next';

import {
  createAiProvider,
  updateAiProvider,
  type AiProvider,
  type AiProviderDriver,
  type AiProviderWrite,
} from '@/api/v1/aiProviders';
import { isAdminApiError, isAdminSystemError, type AdminApiError } from '@/lib/adminClient';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { AdminCopyButton } from '@/components/AdminErrorNotice';

export interface AiProviderFormModalProps {
  visible: boolean;
  provider: AiProvider | null;
  onClose: () => void;
  onSaved: () => void;
}

interface FormValues {
  name?: string;
  driver?: AiProviderDriver;
  endpoint?: string;
  model?: string;
  api_key?: string;
  status?: boolean;
}

const DRIVER_VALUES: AiProviderDriver[] = ['openai', 'anthropic'];
const FORM_FIELDS = ['name', 'driver', 'endpoint', 'model', 'api_key'] as const;

type FormField = (typeof FORM_FIELDS)[number];

function isFormField(field: string): field is FormField {
  return (FORM_FIELDS as readonly string[]).includes(field);
}

function resolveDriver(value: string | undefined): AiProviderDriver {
  return DRIVER_VALUES.find((driver) => driver === value) ?? 'openai';
}

/** 新增/编辑供应商弹窗；密钥输入框编辑态始终为空，留空即保留原密钥。 */
export function AiProviderFormModal({ visible, provider, onClose, onSaved }: AiProviderFormModalProps) {
  const { t } = useTranslation('aiProviders');
  const formApiRef = useRef<FormApi<FormValues> | null>(null);
  const [saving, setSaving] = useState(false);
  const [systemError, setSystemError] = useState<AdminApiError | null>(null);
  const [submitError, setSubmitError] = useState('');

  const isEdit = provider !== null;

  useEffect(() => {
    if (!visible) {
      return;
    }
    const api = formApiRef.current;
    if (!api) {
      return;
    }
    api.reset();
    setSystemError(null);
    setSubmitError('');
    api.setValues({
      name: provider?.name ?? '',
      driver: provider?.driver ?? 'openai',
      endpoint: provider?.endpoint ?? '',
      model: provider?.model ?? '',
      api_key: '',
      status: provider ? provider.status === 1 : true,
    });
  }, [visible, provider]);

  const saveProvider = async (values: FormValues) => {
    if (saving) {
      return;
    }
    setSaving(true);
    setSystemError(null);
    setSubmitError('');
    const apiKey = values.api_key?.trim() ?? '';
    const body: AiProviderWrite = {
      name: (values.name ?? '').trim(),
      driver: resolveDriver(values.driver),
      endpoint: (values.endpoint ?? '').trim(),
      model: (values.model ?? '').trim(),
      status: values.status === false ? 2 : 1,
    };
    if (apiKey !== '') {
      body.api_key = apiKey;
    }
    if (isEdit) {
      body.version = provider.version;
    }

    try {
      const saved = isEdit
        ? await updateAiProvider(provider.id, body)
        : await createAiProvider(body);
      Toast.success(t(isEdit ? 'toast.saved' : 'toast.added', { name: saved.name }));
      onSaved();
      onClose();
    } catch (error) {
      if (isAdminSystemError(error)) {
        setSystemError(error);
      } else if (isAdminApiError(error)) {
        let fieldError = false;
        for (const [field, messages] of Object.entries(error.fields ?? {})) {
          const message = messages[0];
          if (message && isFormField(field)) {
            formApiRef.current?.setError(field, message);
            fieldError = true;
          }
        }
        if (!fieldError) {
          setSubmitError(adminErrorMessage(error, t('common:errors.system.message')));
        }
      } else {
        setSubmitError(adminErrorMessage(error, t('common:errors.system.message')));
      }
    } finally {
      setSaving(false);
    }
  };

  const handleSubmit = (values: FormValues) => {
    if (isEdit && provider.status === 1 && values.status === false) {
      confirmDanger({
        title: t('confirm.disableTitle', { name: provider.name }),
        content: t('confirm.disableContent'),
        okText: t('actions.disable'),
        cancelText: t('actions.thinkAgain'),
        okType: 'danger',
        onOk: () => void saveProvider(values),
      });
      return;
    }
    void saveProvider(values);
  };

  return (
    <Modal
      visible={visible}
      title={isEdit ? t('form.editTitle') : t('form.addTitle')}
      onCancel={onClose}
      width={620}
      footer={
        <div className="flex justify-end gap-2">
          <Button onClick={onClose} disabled={saving}>
            {t('common:actions.cancel')}
          </Button>
          <Button theme="solid" loading={saving} onClick={() => formApiRef.current?.submitForm()}>
            {isEdit ? t('form.save') : t('form.create')}
          </Button>
        </div>
      }
    >
      {systemError ? (
        <Banner
          type="danger"
          closeIcon={null}
          description={
            <span>
              {t('common:errors.system.message')} <AdminCopyButton error={systemError} />
            </span>
          }
          style={{ marginBottom: 12 }}
        />
      ) : null}
      {submitError ? (
        <Banner type="danger" closeIcon={null} description={submitError} style={{ marginBottom: 12 }} />
      ) : null}
      <Form<FormValues>
        getFormApi={(api) => {
          formApiRef.current = api;
        }}
        onSubmit={handleSubmit}
        labelPosition="top"
      >
        <Form.Input
          field="name"
          label={t('form.name')}
          placeholder={t('form.namePlaceholder')}
          rules={[{ required: true, message: t('form.nameRequired') }]}
          maxLength={64}
          showClear
          autoFocus
        />
        <Form.Select
          field="driver"
          label={t('form.driver')}
          optionList={[
            { label: t('drivers.openai'), value: 'openai' },
            { label: t('drivers.anthropic'), value: 'anthropic' },
          ]}
          rules={[{ required: true, message: t('form.driverRequired') }]}
        />
        <Form.Input
          field="endpoint"
          label={t('form.endpoint')}
          placeholder={t('form.endpointPlaceholder')}
          helpText={t('form.endpointHint')}
          rules={[{ required: true, message: t('form.endpointRequired') }]}
          maxLength={512}
          showClear
        />
        <Form.Input
          field="model"
          label={t('form.model')}
          placeholder={t('form.modelPlaceholder')}
          rules={[{ required: true, message: t('form.modelRequired') }]}
          maxLength={128}
          showClear
        />
        <Form.Input
          field="api_key"
          mode="password"
          label={t('form.apiKey')}
          placeholder={isEdit ? t('form.apiKeyEditPlaceholder') : t('form.apiKeyPlaceholder')}
          helpText={
            isEdit && provider.has_key
              ? t('form.apiKeyEditHint', { last4: provider.key_last4 })
              : t('form.apiKeyHint')
          }
          rules={isEdit ? [] : [{ required: true, message: t('form.apiKeyRequired') }]}
          maxLength={512}
          autoComplete="new-password"
        />
        <Form.Switch field="status" label={t('form.enabled')} />
        <Typography.Text type="tertiary" size="small">
          {t('form.securityHint')}
        </Typography.Text>
      </Form>
    </Modal>
  );
}
