import { useRef, useState } from 'react';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button, Card, Input, Skeleton, Tabs, Toast, Typography } from '@douyinfe/semi-ui';

import {
  getAppearanceSettings,
  saveAppearanceSettings,
  type AppearanceDraft,
} from '@/api/v1/systemSettings';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { FIELD_NAME_WIDTH } from '@/components/fieldWidth';
import { PageHeader } from '@/components/PageHeader';
import { adminErrorMessage } from '@/lib/adminError';

const QUERY_KEY = ['v1', 'settings-appearance'] as const;

const TAB_KEYS = ['appearance', 'security', 'fileNotify', 'openApi'] as const;
type TabKey = (typeof TAB_KEYS)[number];

const LOGO_TYPES = new Set(['image/png', 'image/jpeg', 'image/webp']);
// 200KB 原图转成 data URL 约 270KB 字符，单条设置远低于 localStorage 量级。
const LOGO_MAX_BYTES = 200 * 1024;
const TEXT_MAX_LENGTH = 80;

function isTabKey(value: string | null): value is TabKey {
  return TAB_KEYS.includes(value as TabKey);
}

function draftOf(data: AppearanceDraft | undefined): AppearanceDraft | null {
  if (!data) return null;
  return { logo: data.logo, system_name: data.system_name, welcome_message: data.welcome_message };
}

function sameDraft(a: AppearanceDraft, b: AppearanceDraft): boolean {
  return a.logo === b.logo && a.system_name === b.system_name && a.welcome_message === b.welcome_message;
}

function validText(value: string): boolean {
  return value.trim().length > 0 && value.length <= TEXT_MAX_LENGTH;
}

function textErrorKey(value: string): 'appearance.textRequired' | 'appearance.textTooLong' | null {
  if (value.trim().length === 0) return 'appearance.textRequired';
  if (value.length > TEXT_MAX_LENGTH) return 'appearance.textTooLong';
  return null;
}

/**
 * 系统设置：四个标签中只有「外观与基础信息」本批可编辑保存，
 * 其余三个标签只说明原因，不提供任何可填写、可保存的控件。
 * 当前标签镜像进 ?tab=，切换标签不重取数据、不整页闪烁。
 */
export function SettingsAppearancePage() {
  const { t } = useTranslation('systemSettings');
  const queryClient = useQueryClient();
  const [searchParams, setSearchParams] = useSearchParams();
  const tabParam = searchParams.get('tab');
  const activeTab: TabKey = isTabKey(tabParam) ? tabParam : 'appearance';

  const query = useQuery({ queryKey: QUERY_KEY, queryFn: getAppearanceSettings });
  const [edited, setEdited] = useState<AppearanceDraft | null>(null);
  const logoInput = useRef<HTMLInputElement>(null);

  const serverDraft = draftOf(query.data);
  const draft = edited ?? serverDraft;
  const dirty = Boolean(edited && serverDraft && !sameDraft(edited, serverDraft));
  const textInvalid = !draft || !validText(draft.system_name) || !validText(draft.welcome_message);
  const nameErrorKey = draft ? textErrorKey(draft.system_name) : null;
  const welcomeErrorKey = draft ? textErrorKey(draft.welcome_message) : null;
  const isAppearance = activeTab === 'appearance';

  const save = useMutation({
    mutationFn: (values: AppearanceDraft) => saveAppearanceSettings(values),
    onSuccess: async () => {
      Toast.success(t('appearance.saved'));
      setEdited(null);
      await queryClient.invalidateQueries({ queryKey: QUERY_KEY });
    },
    onError: (error) => {
      Toast.error(adminErrorMessage(error, t('appearance.saveFailed')));
    },
  });

  const handleTabChange = (key: string) => {
    if (key === activeTab || !isTabKey(key)) return;
    setSearchParams(
      (prev) => {
        const next = new URLSearchParams(prev);
        next.set('tab', key);
        return next;
      },
      { replace: true },
    );
  };

  const editDraft = (patch: Partial<AppearanceDraft>) => {
    if (!draft) return;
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
    const reader = new FileReader();
    reader.onload = () => {
      if (typeof reader.result === 'string') {
        editDraft({ logo: reader.result });
      }
    };
    reader.onerror = () => Toast.error(t('appearance.logoReadError'));
    reader.readAsDataURL(file);
  };

  const handleRestore = () => setEdited(null);

  const pendingTabContent = (titleKey: string, descKey: string) => (
    <Card>
      <Empty title={t(titleKey)} description={t(descKey)} />
    </Card>
  );

  const barHint = !isAppearance
    ? t('bar.pendingHint')
    : dirty
      ? t('bar.dirtyHint')
      : t('bar.cleanHint');

  return (
    <div className="flex flex-col gap-4">
      <PageHeader title={t('title')} subtitle={t('subtitle')} />
      <Tabs activeKey={activeTab} onChange={handleTabChange}>
        <Tabs.TabPane itemKey="appearance" tab={t('tabs.appearance')}>
          {query.isError || query.isPaused ? (
            <ErrorState
              kind="error"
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
                    <div
                      className="flex h-16 w-16 items-center justify-center overflow-hidden rounded-lg border border-[var(--semi-color-border)] bg-[var(--semi-color-fill-0)]"
                    >
                      {draft.logo ? (
                        <img src={draft.logo} alt={t('appearance.logo')} className="h-full w-full object-contain" />
                      ) : (
                        <Typography.Text type="tertiary" size="small">
                          {t('appearance.logoEmpty')}
                        </Typography.Text>
                      )}
                    </div>
                    <div className="flex flex-col gap-2">
                      <div className="flex items-center gap-2">
                        <Button theme="light" onClick={() => logoInput.current?.click()}>
                          {t('appearance.logoPick')}
                        </Button>
                        {draft.logo ? (
                          <Button theme="light" onClick={() => editDraft({ logo: '' })}>
                            {t('appearance.logoRemove')}
                          </Button>
                        ) : null}
                      </div>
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
                      style={{ width: FIELD_NAME_WIDTH }}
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
                      style={{ width: FIELD_NAME_WIDTH }}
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
        </Tabs.TabPane>
        <Tabs.TabPane itemKey="security" tab={t('tabs.security')}>
          {pendingTabContent('pending.securityTitle', 'pending.securityDesc')}
        </Tabs.TabPane>
        <Tabs.TabPane itemKey="fileNotify" tab={t('tabs.fileNotify')}>
          {pendingTabContent('pending.fileNotifyTitle', 'pending.fileNotifyDesc')}
        </Tabs.TabPane>
        <Tabs.TabPane itemKey="openApi" tab={t('tabs.openApi')}>
          {pendingTabContent('pending.openApiTitle', 'pending.openApiDesc')}
        </Tabs.TabPane>
      </Tabs>

      {/* 外观标签加载失败/加载中时收起保存栏：错误态的重试是页面上唯一实心主按钮。 */}
      {isAppearance && (query.isError || query.isPaused || query.isPending) ? null : (
        <div className="sticky bottom-0 flex items-center justify-end gap-3 rounded-lg border border-[var(--semi-color-border)] bg-[var(--semi-color-bg-1)] px-4 py-3">
          <Typography.Text type="secondary" size="small">
            {barHint}
          </Typography.Text>
          {isAppearance ? (
            <Button theme="light" disabled={!dirty || save.isPending} onClick={handleRestore}>
              {t('bar.restore')}
            </Button>
          ) : null}
          <Button
            theme="solid"
            disabled={!isAppearance || textInvalid || !dirty}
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
