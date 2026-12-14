import { useState } from 'react';

import { Button, Card, Input, Pagination, Select, Skeleton, Table, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { IconPlus, IconRefresh, IconSearch } from '@douyinfe/semi-icons';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import {
  createSystemOption,
  deleteSystemOption,
  listSystemOptions,
  updateSystemOption,
  updateSystemOptionStatus,
  type SystemOption,
  type SystemOptionWrite,
} from '@/api/v1/systemOptions';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage, isAdminForbidden } from '@/lib/adminError';
import { confirmAction, confirmDanger } from '@/lib/confirmAction';
import { formatDateTime } from '@/lib/format';
import { SystemOptionEditModal } from './SystemOptionEditModal';

const PAGE_SIZE = 10;
const QUERY_KEY = ['system-settings', 'options'] as const;

function valueText(option: SystemOption, t: (key: string) => string): string {
  if (option.value_type === 'boolean') {
    return option.value === true ? t('options.values.on') : t('options.values.off');
  }
  return String(option.value);
}

/** 系统配置项面板：查询、新增、编辑、启停、删除，保存后提示立即生效。 */
export function SystemOptionsPanel() {
  const { t } = useTranslation('systemSettings');
  const queryClient = useQueryClient();
  const canUpdate = useCan('system:settings:update');
  const [keywordInput, setKeywordInput] = useState('');
  const [keyword, setKeyword] = useState('');
  const [group, setGroup] = useState<SystemOption['group'] | ''>('');
  const [page, setPage] = useState(1);
  const [editor, setEditor] = useState<{ open: boolean; option: SystemOption | null }>({ open: false, option: null });
  const [saveError, setSaveError] = useState<string | null>(null);

  const query = useQuery({
    queryKey: [...QUERY_KEY, { keyword, group, page }],
    queryFn: () => listSystemOptions({ keyword: keyword || undefined, group: group || undefined, page, page_size: PAGE_SIZE }),
    placeholderData: (previous) => previous,
  });

  const invalidate = () => queryClient.invalidateQueries({ queryKey: QUERY_KEY });

  const save = useMutation({
    mutationFn: ({ id, values }: { id: string | null; values: SystemOptionWrite }) =>
      id ? updateSystemOption(id, values) : createSystemOption(values),
    onSuccess: () => {
      Toast.success(t('options.saved'));
      setEditor({ open: false, option: null });
      setSaveError(null);
      void invalidate();
    },
    onError: (error) => {
      setSaveError(adminErrorMessage(error, t('options.saveFailed')));
    },
  });

  const status = useMutation({
    mutationFn: ({ id, next }: { id: string; next: SystemOption['status'] }) => updateSystemOptionStatus(id, next),
    onSuccess: (_data, vars) => {
      Toast.success(vars.next === 'enabled' ? t('options.enabled') : t('options.disabled'));
      void invalidate();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('options.saveFailed'))),
  });

  const remove = useMutation({
    mutationFn: (id: string) => deleteSystemOption(id),
    onSuccess: () => {
      Toast.success(t('options.deleted'));
      void invalidate();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('options.deleteFailed'))),
  });

  const submitEditor = (values: SystemOptionWrite) => {
    setSaveError(null);
    save.mutate({ id: editor.option?.id ?? null, values });
  };

  const toggleStatus = (item: SystemOption) => {
    const disabling = item.status === 'enabled';
    const confirm = disabling ? confirmDanger : confirmAction;
    confirm({
      title: t(disabling ? 'options.disableTitle' : 'options.enableTitle', { name: item.label }),
      content: t(disabling ? 'options.disableContent' : 'options.enableContent'),
      okText: disabling ? t('options.disable') : t('options.enable'),
      cancelText: t('common:actions.cancel'),
      onOk: () => status.mutate({ id: item.id, next: disabling ? 'disabled' : 'enabled' }),
    });
  };

  const requestDelete = (item: SystemOption) => {
    confirmDanger({
      title: t('options.deleteTitle', { name: item.label }),
      content: t('options.deleteContent'),
      okText: t('options.delete'),
      cancelText: t('common:actions.cancel'),
      onOk: () => remove.mutate(item.id),
    });
  };

  const columns: ColumnProps<SystemOption>[] = [
    {
      title: t('options.columns.name'),
      dataIndex: 'label',
      render: (_value, item) => (
        <div>
          <div className="flex items-center gap-2">
            <Typography.Text strong>{item.label}</Typography.Text>
            {item.is_system ? <Tag size="small">{t('options.builtin')}</Tag> : null}
          </div>
          <Typography.Text type="tertiary" size="small" code>{item.key}</Typography.Text>
        </div>
      ),
    },
    {
      title: t('options.columns.group'),
      dataIndex: 'group',
      width: 110,
      render: (value) => t(`options.groups.${String(value)}`),
    },
    {
      title: t('options.columns.value'),
      dataIndex: 'value',
      width: 150,
      render: (_value, item) => (
        <div>
          <Typography.Text ellipsis={{ showTooltip: true }}>{valueText(item, t)}</Typography.Text>
          <Typography.Text type="tertiary" size="small">{t(`options.types.${item.value_type}`)}</Typography.Text>
        </div>
      ),
    },
    {
      title: t('options.columns.status'),
      dataIndex: 'status',
      width: 90,
      render: (value) => (
        <Tag color={value === 'enabled' ? 'green' : 'grey'} size="small">
          {value === 'enabled' ? t('options.statusEnabled') : t('options.statusDisabled')}
        </Tag>
      ),
    },
    {
      title: t('options.columns.updateTime'),
      dataIndex: 'update_time',
      width: 160,
      render: (value) => formatDateTime(String(value)),
    },
    {
      title: t('options.columns.actions'),
      width: 180,
      fixed: 'right',
      render: (_value, item) => canUpdate ? (
        <div className="flex items-center gap-1">
          <Button size="small" theme="borderless" onClick={() => setEditor({ open: true, option: item })}>
            {t('options.edit')}
          </Button>
          <Button size="small" theme="borderless" type={item.status === 'enabled' ? 'warning' : 'primary'} onClick={() => toggleStatus(item)}>
            {item.status === 'enabled' ? t('options.disable') : t('options.enable')}
          </Button>
          {!item.is_system ? (
            <Button size="small" theme="borderless" type="danger" onClick={() => requestDelete(item)}>
              {t('options.delete')}
            </Button>
          ) : null}
        </div>
      ) : null,
    },
  ];

  const rows = query.data?.items ?? [];
  const total = query.data?.total ?? 0;

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-center gap-3">
        <Input
          prefix={<IconSearch />}
          value={keywordInput}
          showClear
          placeholder={t('options.searchPlaceholder')}
          className="w-64"
          onChange={setKeywordInput}
          onEnterPress={() => {
            setKeyword(keywordInput.trim());
            setPage(1);
          }}
        />
        <Button
          theme="solid"
          type="primary"
          onClick={() => {
            setKeyword(keywordInput.trim());
            setPage(1);
          }}
        >
          {t('common:actions.search')}
        </Button>
        <Select
          value={group}
          className="w-40"
          optionList={[
            { label: t('options.groupAll'), value: '' },
            ...(['security', 'file', 'notification', 'task'] as const).map((item) => ({
              label: t(`options.groups.${item}`),
              value: item,
            })),
          ]}
          onChange={(value) => {
            setGroup(String(value ?? '') as SystemOption['group'] | '');
            setPage(1);
          }}
        />
        <div className="ml-auto flex items-center gap-2">
          <Button icon={<IconRefresh />} loading={query.isRefetching} onClick={() => void query.refetch()}>
            {t('common:actions.refresh')}
          </Button>
          {canUpdate ? (
            <Button theme="solid" type="primary" icon={<IconPlus />} onClick={() => setEditor({ open: true, option: null })}>
              {t('options.create')}
            </Button>
          ) : null}
        </div>
      </div>

      {query.isError || query.isPaused ? (
        <ErrorState
          kind={isAdminForbidden(query.error) ? '403' : 'error'}
          error={query.error}
          paused={query.isPaused}
          onRetry={() => void query.refetch()}
          showHome={false}
        />
      ) : query.isPending ? (
        <Card>
          <Skeleton loading placeholder={<Skeleton.Paragraph rows={7} />}>
            <div />
          </Skeleton>
        </Card>
      ) : (
        <Card>
          <Table<SystemOption>
            columns={columns}
            dataSource={rows}
            rowKey="id"
            loading={query.isFetching}
            pagination={false}
            empty={<Empty title={t('options.empty')} description={t('options.emptyDesc')} />}
          />
          {total > PAGE_SIZE ? (
            <div className="mt-3 flex justify-end">
              <Pagination currentPage={page} pageSize={PAGE_SIZE} total={total} showTotal onPageChange={setPage} />
            </div>
          ) : null}
        </Card>
      )}

      <SystemOptionEditModal
        key={`${editor.open ? 'open' : 'closed'}-${editor.option?.id ?? 'new'}`}
        open={editor.open}
        option={editor.option}
        saving={save.isPending}
        serverError={saveError}
        onCancel={() => setEditor({ open: false, option: null })}
        onSubmit={submitEditor}
      />
    </div>
  );
}
