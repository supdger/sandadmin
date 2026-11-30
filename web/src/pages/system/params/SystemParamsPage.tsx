import { useState } from 'react';

import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { Button, Card, Input, InputNumber, Skeleton, Toast, Typography } from '@douyinfe/semi-ui';

import { listSystemParams, updateSystemParams, type SystemParam, type SystemParamValue } from '@/api/v1/systemParams';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { adminErrorMessage } from '@/lib/adminError';
import { useLayoutSettings } from '@/stores/layout';

const QUERY_KEY = ['v1', 'system-params'] as const;

type DraftValues = Record<string, SystemParamValue>;
type ParamGroup = 'display' | 'list';

function groupOf(item: SystemParam): ParamGroup {
  return item.key === 'system_display_name' ? 'display' : 'list';
}

function sameDraft(left: DraftValues, right: DraftValues): boolean {
  const keys = Array.from(new Set([...Object.keys(left), ...Object.keys(right)])).sort();
  return keys.every((key) => left[key] === right[key]);
}

export function SystemParamsPage() {
  const { t } = useTranslation('systemParams');
  const queryClient = useQueryClient();
  const { sidebarCollapsed } = useLayoutSettings();
  const query = useQuery({ queryKey: QUERY_KEY, queryFn: listSystemParams });
  const [editedDraft, setEditedDraft] = useState<DraftValues | null>(null);
  const serverDraft: DraftValues = Object.fromEntries(
    (query.data?.items ?? []).map((item) => [item.key, item.value]),
  );
  const draft = editedDraft ?? serverDraft;

  const save = useMutation({
    mutationFn: (values: DraftValues) => updateSystemParams(values),
    onSuccess: async () => {
      Toast.success(t('saved'));
      setEditedDraft(null);
      await queryClient.invalidateQueries({ queryKey: QUERY_KEY });
    },
    onError: (error) => {
      Toast.error(adminErrorMessage(error, t('saveFailed')));
    },
  });

  const items = query.data?.items ?? [];
  // 校验按当前项逐项判断；保存禁用仍看整体。
  const itemInvalid = (item: SystemParam): boolean => {
    const value = draft[item.key];
    if (item.input_kind === 'number') {
      // NaN 是 number 但比较全为 false，必须单独挡掉，否则清空输入会被当成合法值。
      return typeof value !== 'number' || !Number.isFinite(value) || value < (item.min ?? 0) || value > (item.max ?? 100);
    }
    return typeof value !== 'string' || value.trim().length === 0;
  };
  const hasInvalid = items.some(itemInvalid);
  const dirty = editedDraft !== null && !sameDraft(editedDraft, serverDraft);
  const groups: ParamGroup[] = ['display', 'list'];

  const renderItem = (item: SystemParam) => (
    <div key={item.key} className="grid grid-cols-1 gap-2 md:grid-cols-[220px_320px] md:items-start">
      <div>
        <Typography.Text strong>{item.name}</Typography.Text>
        <div>
          <Typography.Text type="secondary" size="small">
            {item.description}
          </Typography.Text>
        </div>
      </div>
      <div>
        {item.input_kind === 'number' ? (
          <InputNumber
            value={typeof draft[item.key] === 'number' ? (draft[item.key] as number) : undefined}
            min={item.min}
            max={item.max}
            suffix={item.unit}
            style={{ width: 180 }}
            onChange={(value) => setEditedDraft({ ...draft, [item.key]: typeof value === 'number' ? value : 0 })}
          />
        ) : (
          <Input
            value={typeof draft[item.key] === 'string' ? (draft[item.key] as string) : ''}
            maxLength={80}
            showClear
            style={{ width: 320 }}
            onChange={(value) => setEditedDraft({ ...draft, [item.key]: value })}
          />
        )}
        {itemInvalid(item) ? (
          <div>
            <Typography.Text type="danger" size="small">
              {item.input_kind === 'number'
                ? t('numberRange', { min: item.min ?? 0, max: item.max ?? 100 })
                : t('valueRequired')}
            </Typography.Text>
          </div>
        ) : null}
      </div>
    </div>
  );

  return (
    <div className="flex flex-col gap-4 pb-20">
      <PageHeader title={t('title')} subtitle={t('subtitle')} />
      <Typography.Text type="secondary" size="small">
        {t('securityNotice')}
      </Typography.Text>

      {query.isError || query.isPaused ? (
        <ErrorState kind="error" error={query.error} paused={query.isPaused} onRetry={() => void query.refetch()} showHome={false} />
      ) : query.isPending ? (
        <Card>
          <Skeleton placeholder={<Skeleton.Paragraph rows={5} />} loading />
        </Card>
      ) : items.length === 0 ? (
        <Empty title={t('empty')} description={t('emptyDesc')}>
          <Button onClick={() => void query.refetch()}>{t('retry')}</Button>
        </Empty>
      ) : (
        <>
          <div className="flex flex-col gap-4">
            {groups.map((group) => {
              const groupItems = items.filter((item) => groupOf(item) === group);
              if (groupItems.length === 0) return null;
              return (
                <Card key={group}>
                  <div className="mb-5">
                    <Typography.Title heading={5} style={{ margin: 0 }}>
                      {t(`groups.${group}.title`)}
                    </Typography.Title>
                    <div>
                      <Typography.Text type="secondary" size="small">
                        {t(`groups.${group}.description`)}
                      </Typography.Text>
                    </div>
                  </div>
                  <div className="flex flex-col gap-5">{groupItems.map(renderItem)}</div>
                </Card>
              );
            })}
          </div>

          <div
            className="fixed bottom-0 z-20 border-t border-[var(--semi-color-border)] bg-[var(--semi-color-bg-1)] px-6 py-3 shadow-[0_-4px_16px_rgba(0,0,0,0.06)]"
            style={{ left: sidebarCollapsed ? 60 : 240, right: 0 }}
          >
            <div className="flex items-center justify-end gap-3">
              {dirty ? (
                <Typography.Text type="warning" size="small">
                  {t('unsavedHint')}
                </Typography.Text>
              ) : null}
              <Button
                theme="solid"
                type="primary"
                loading={save.isPending}
                disabled={hasInvalid || !dirty}
                onClick={() => save.mutate(draft)}
              >
                {save.isPending ? t('saving') : t('save')}
              </Button>
            </div>
          </div>
        </>
      )}
    </div>
  );
}
