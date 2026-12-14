import { useEffect, useRef, useState } from 'react';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Button, Card, Input, Skeleton, Tabs, Toast, Typography } from '@douyinfe/semi-ui';

import { uploadFile } from '@/api/v1/files';
import {
  getAppearanceSettings,
  saveAppearanceSettings,
  type AppearanceDraft,
  type AppearanceSettings,
} from '@/api/v1/systemSettings';
import { ErrorState } from '@/components/ErrorState';
import { FIELD_NAME_WIDTH } from '@/components/fieldWidth';
import { PageHeader } from '@/components/PageHeader';
import { SystemOptionsPanel } from './SystemOptionsPanel';
import { APPEARANCE_SETTINGS_QUERY_KEY } from '@/hooks/useAppearanceSettings';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage, isAdminForbidden } from '@/lib/adminError';

const QUERY_KEY = APPEARANCE_SETTINGS_QUERY_KEY;
const LOGO_TYPES = new Set(['image/png', 'image/jpeg', 'image/webp']);
const LOGO_MAX_BYTES = 2 * 1024 * 1024;
const TEXT_MAX_LENGTH = 80;

function draftOf(data: AppearanceSettings | undefined): AppearanceDraft | null {
  if (!data) return null;
  return {
    logo_file_id: data.logo_file_id,
    system_name: data.system_name,
    welcome_message: data.welcome_message,
  };
}

function sameDraft(a: AppearanceDraft, b: AppearanceDraft): boolean {
  return (
    a.logo_file_id === b.logo_file_id &&
    a.system_name === b.system_name &&
    a.welcome_message === b.welcome_message
  );
}

function validText(value: string): boolean {
  return value.trim().length > 0 && value.length <= TEXT_MAX_LENGTH;
}

function textErrorKey(value: string): 'appearance.textRequired' | 'appearance.textTooLong' | null {
  if (value.trim().length === 0) return 'appearance.textRequired';
  if (value.length > TEXT_MAX_LENGTH) return 'appearance.textTooLong';
  return null;
}

/** 外观与基础信息设置；读取需要 system:settings:index，保存控件按 update 权限收口。 */
function AppearancePanel() {
  const { t } = useTranslation('systemSettings');
  const queryClient = useQueryClient();
  const canUpdate = useCan('system:settings:update');

  const query = useQuery({ queryKey: QUERY_KEY, queryFn: getAppearanceSettings });
  const [edited, setEdited] = useState<AppearanceDraft | null>(null);
  const [localLogoUrl, setLocalLogoUrl] = useState<string | null>(null);
  const logoInput = useRef<HTMLInputElement>(null);

  const serverDraft = draftOf(query.data);
  const draft = edited ?? serverDraft;
  const dirty = Boolean(edited && serverDraft && !sameDraft(edited, serverDraft));
  const textInvalid = !draft || !validText(draft.system_name) || !validText(draft.welcome_message);
  const nameErrorKey = draft ? textErrorKey(draft.system_name) : null;
  const welcomeErrorKey = draft ? textErrorKey(draft.welcome_message) : null;
  const shownLogoUrl = localLogoUrl ?? query.data?.logo_url ?? null;

  useEffect(() => {
    return () => {
      if (localLogoUrl) URL.revokeObjectURL(localLogoUrl);
    };
  }, [localLogoUrl]);

  const save = useMutation({
    mutationFn: (values: AppearanceDraft) => saveAppearanceSettings(values),
    onSuccess: async () => {
      Toast.success(t('appearance.saved'));
      setEdited(null);
      setLocalLogoUrl(null);
      await queryClient.invalidateQueries({ queryKey: QUERY_KEY });
    },
    onError: (error) => {
      Toast.error(adminErrorMessage(error, t('appearance.saveFailed')));
    },
  });

  const uploadLogo = useMutation({
    mutationFn: (file: File) => uploadFile(file, { visibility: 'public' }),
    onSuccess: (file) => {
      editDraft({ logo_file_id: file.id });
    },
    onError: (error) => {
      Toast.error(adminErrorMessage(error, t('appearance.logoUploadFailed')));
    },
  });

  const editDraft = (patch: Partial<AppearanceDraft>) => {
    if (!draft || !canUpdate) return;
    setEdited({ ...draft, ...patch });
  };

  const handleLogoFile = (file: File) => {
    if (!LOGO_TYPES.has(file.type)) {
      Toast.error(t('appearance.logoTypeError'));
      return;
    }
    if (file.size > LOGO_MAX_BYTES) {
      Toast.error(t('appearance.logoSizeError'));
      return;
    }
    if (localLogoUrl) URL.revokeObjectURL(localLogoUrl);
    setLocalLogoUrl(URL.createObjectURL(file));
    uploadLogo.mutate(file);
  };

  const handleRestore = () => {
    setEdited(null);
    setLocalLogoUrl(null);
  };

  const barHint = !canUpdate
    ? t('bar.readonlyHint')
    : dirty
      ? t('bar.dirtyHint')
      : t('bar.cleanHint');

  return (
    <div className="flex flex-col gap-4">
      {query.isError || query.isPaused ? (
        <ErrorState
          kind={isAdminForbidden(query.error) ? '403' : 'error'}
          error={query.error}
          paused={query.isPaused}
          onRetry={() => void query.refetch()}
          showHome={false}
        />
      ) : query.isPending || !draft ? (
        <Card>
          <Skeleton placeholder={<Skeleton.Paragraph rows={4} />} loading />
        </Card>
      ) : (
        <Card>
          <div className="flex flex-col gap-5">
            <div className="grid grid-cols-1 gap-2 md:grid-cols-[220px_1fr] md:items-start">
              <div>
                <Typography.Text strong>{t('appearance.logo')}</Typography.Text>
                <div>
                  <Typography.Text type="secondary" size="small">
                    {t('appearance.logoHint')}
                  </Typography.Text>
                </div>
              </div>
              <div className="flex items-center gap-3">
                <div className="flex h-16 w-16 items-center justify-center overflow-hidden rounded-lg border border-[var(--semi-color-border)] bg-[var(--semi-color-fill-0)]">
                  {shownLogoUrl ? (
                    <img src={shownLogoUrl} alt={t('appearance.logo')} className="h-full w-full object-contain" />
                  ) : (
                    <Typography.Text type="tertiary" size="small">
                      {t('appearance.logoEmpty')}
                    </Typography.Text>
                  )}
                </div>
                <div className="flex items-center gap-2">
                  <Button
                    theme="light"
                    disabled={!canUpdate}
                    loading={uploadLogo.isPending}
                    onClick={() => logoInput.current?.click()}
                  >
                    {uploadLogo.isPending ? t('appearance.logoUploading') : t('appearance.logoPick')}
                  </Button>
                  {draft.logo_file_id ? (
                    <Button theme="light" disabled={!canUpdate} onClick={() => editDraft({ logo_file_id: null })}>
                      {t('appearance.logoRemove')}
                    </Button>
                  ) : null}
                </div>
                <input
                  ref={logoInput}
                  type="file"
                  accept="image/png,image/jpeg,image/webp"
                  hidden
                  onChange={(e) => {
                    const file = e.target.files?.[0];
                    e.target.value = '';
                    if (file) handleLogoFile(file);
                  }}
                />
              </div>
            </div>

            <div className="grid grid-cols-1 gap-2 md:grid-cols-[220px_1fr] md:items-start">
              <div>
                <Typography.Text strong>{t('appearance.name')}</Typography.Text>
                <div>
                  <Typography.Text type="secondary" size="small">
                    {t('appearance.nameHint')}
                  </Typography.Text>
                </div>
              </div>
              <div>
                <Input
                  value={draft.system_name}
                  maxLength={TEXT_MAX_LENGTH}
                  showClear
                  disabled={!canUpdate}
                  style={{ width: FIELD_NAME_WIDTH, maxWidth: '100%' }}
                  placeholder={t('appearance.namePlaceholder')}
                  onChange={(value) => editDraft({ system_name: value })}
                />
                {nameErrorKey ? (
                  <div>
                    <Typography.Text type="danger" size="small">
                      {t(nameErrorKey)}
                    </Typography.Text>
                  </div>
                ) : null}
              </div>
            </div>

            <div className="grid grid-cols-1 gap-2 md:grid-cols-[220px_1fr] md:items-start">
              <div>
                <Typography.Text strong>{t('appearance.welcome')}</Typography.Text>
                <div>
                  <Typography.Text type="secondary" size="small">
                    {t('appearance.welcomeHint')}
                  </Typography.Text>
                </div>
              </div>
              <div>
                <Input
                  value={draft.welcome_message}
                  maxLength={TEXT_MAX_LENGTH}
                  showClear
                  disabled={!canUpdate}
                  style={{ width: FIELD_NAME_WIDTH, maxWidth: '100%' }}
                  placeholder={t('appearance.welcomePlaceholder')}
                  onChange={(value) => editDraft({ welcome_message: value })}
                />
                {welcomeErrorKey ? (
                  <div>
                    <Typography.Text type="danger" size="small">
                      {t(welcomeErrorKey)}
                    </Typography.Text>
                  </div>
                ) : null}
              </div>
            </div>
          </div>
        </Card>
      )}

      {query.isError || query.isPaused || query.isPending ? null : (
        <div className="sticky bottom-0 flex flex-wrap items-center justify-end gap-3 rounded-lg border border-[var(--semi-color-border)] bg-[var(--semi-color-bg-1)] px-4 py-3">
          <Typography.Text type="secondary" size="small">
            {barHint}
          </Typography.Text>
          <Button theme="light" disabled={!canUpdate || !dirty || save.isPending} onClick={handleRestore}>
            {t('bar.restore')}
          </Button>
          <Button
            theme="solid"
            disabled={!canUpdate || textInvalid || !dirty || uploadLogo.isPending}
            loading={save.isPending}
            onClick={() => {
              if (draft) save.mutate(draft);
            }}
          >
            {save.isPending ? t('bar.saving') : t('bar.save')}
          </Button>
        </div>
      )}
    </div>
  );
}

/** 系统设置入口：外观与基础信息、运行配置项分栏管理。 */
export function SettingsAppearancePage() {
  const { t } = useTranslation('systemSettings');
  const [tab, setTab] = useState('appearance');

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('title')} subtitle={t('subtitle')} />
      <Tabs activeKey={tab} onChange={setTab} type="line">
        <Tabs.TabPane tab={t('tabs.appearance')} itemKey="appearance" />
        <Tabs.TabPane tab={t('tabs.options')} itemKey="options" />
      </Tabs>
      {tab === 'appearance' ? <AppearancePanel /> : <SystemOptionsPanel />}
    </div>
  );
}
