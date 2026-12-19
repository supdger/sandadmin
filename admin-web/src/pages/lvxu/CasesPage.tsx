import { useEffect, useMemo, useState } from 'react';

import { IconPlus, IconRefresh, IconSearch } from '@douyinfe/semi-icons';
import { Button, Input, Pagination, Select, Table, Tag, Typography } from '@douyinfe/semi-ui';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import type { TagColor } from '@douyinfe/semi-ui/lib/es/tag/interface';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';

import { listLvxuCases, type LvxuCase } from '@/api/v1/lvxuCases';
import { Empty } from '@/components/Empty';
import { ErrorState } from '@/components/ErrorState';
import { PageHeader } from '@/components/PageHeader';
import { useCan } from '@/hooks/useCan';
import { formatDateTime } from '@/lib/format';
import { PATH_LVXU_WORKBENCH } from '@/routes/paths';
import { LVXU_CASE_STAGES } from './lvxuDomain';
import { CaseEditDrawer } from './cases/CaseEditDrawer';
import { getLvxuDeadlineState, type LvxuDeadlineState } from './cases/caseDeadline';

const PAGE_SIZE = 20;

function resolveStageLabel(stage: string, fallback: string | undefined, t: (key: string) => string): string {
  if (fallback) {
    return fallback;
  }
  return (LVXU_CASE_STAGES as readonly string[]).includes(stage) ? t(`cases.stages.${stage}`) : stage;
}

function formatDeadlineText(state: LvxuDeadlineState, t: (key: string, options?: Record<string, unknown>) => string): string {
  if (state.tone === 'none') {
    return t('cases.deadline.none');
  }
  if (state.tone === 'overdue') {
    return t('cases.deadline.overdue', { days: state.days });
  }
  if (state.days === 0) {
    return t('cases.deadline.today');
  }
  return t('cases.deadline.daysLeft', { days: state.days });
}

function resolveStageColor(stage: string): TagColor {
  if (stage === 'closed') return 'grey';
  if (stage === 'enforcement') return 'violet';
  if (stage === 'judgment') return 'purple';
  if (stage === 'trial') return 'blue';
  return 'cyan';
}

/** 律序案件管理：一个搜索框覆盖案号/当事人/案由，临期期限直接在列表里预警。 */
export function CasesPage() {
  const { t } = useTranslation('lvxu');
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const canCreate = useCan('lvxu:case:create');
  const canUpdate = useCan('lvxu:case:update');
  const canAssistant = useCan('lvxu:assistant:chat');

  const [keywordInput, setKeywordInput] = useState('');
  const [keyword, setKeyword] = useState('');
  const [stage, setStage] = useState<string | undefined>();
  const [page, setPage] = useState(1);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [editingCase, setEditingCase] = useState<LvxuCase | null>(null);

  useEffect(() => {
    const timer = window.setTimeout(() => {
      setKeyword(keywordInput.trim());
      setPage(1);
    }, 300);
    return () => window.clearTimeout(timer);
  }, [keywordInput]);

  const casesQuery = useQuery({
    queryKey: ['lvxu', 'cases', { keyword, stage, page }],
    queryFn: () => listLvxuCases({ keyword: keyword || undefined, stage, page, page_size: PAGE_SIZE }),
    placeholderData: (previous) => previous,
  });
  const rows = useMemo(() => casesQuery.data?.items ?? [], [casesQuery.data]);
  const total = casesQuery.data?.total ?? 0;

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['lvxu', 'cases'] });
  };

  const openCreate = () => {
    setEditingCase(null);
    setDrawerOpen(true);
  };
  const openEdit = (item: LvxuCase) => {
    setEditingCase(item);
    setDrawerOpen(true);
  };
  const openAssistant = (item: LvxuCase) => {
    navigate(`${PATH_LVXU_WORKBENCH}?case_no=${encodeURIComponent(item.case_no)}`);
  };

  const columns: ColumnProps<LvxuCase>[] = [
    {
      title: t('cases.columns.caseNo'),
      dataIndex: 'case_no',
      render: (value, item) => (
        <div className="flex min-w-0 flex-col">
          <Typography.Text strong ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
          <Typography.Text type="tertiary" size="small">{formatDateTime(item.update_time)}</Typography.Text>
        </div>
      ),
    },
    {
      title: t('cases.columns.title'),
      dataIndex: 'title',
      render: (value, item) => (
        <div className="flex min-w-0 flex-col">
          <Typography.Text ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
          <Typography.Text type="tertiary" size="small" ellipsis={{ showTooltip: true }}>{item.cause}</Typography.Text>
        </div>
      ),
    },
    {
      title: t('cases.columns.partyName'),
      dataIndex: 'party_name',
      render: (value) => (
        <Typography.Text ellipsis={{ showTooltip: true }}>{String(value ?? '')}</Typography.Text>
      ),
    },
    {
      title: t('cases.columns.stage'),
      dataIndex: 'stage',
      width: 110,
      render: (value, item) => {
        const stageValue = String(value ?? '');
        return <Tag color={resolveStageColor(stageValue)}>{resolveStageLabel(stageValue, item.stage_label, t)}</Tag>;
      },
    },
    {
      title: t('cases.columns.deadline'),
      dataIndex: 'next_deadline_time',
      width: 170,
      render: (value, item) => {
        const state = getLvxuDeadlineState(typeof value === 'string' ? value : null);
        const text = formatDeadlineText(state, t);
        const timeText = formatDateTime(item.next_deadline_time);
        const detailText = item.next_deadline_name ? `${item.next_deadline_name} · ${timeText}` : timeText;
        if (state.tone === 'none') {
          return <Typography.Text type="tertiary">{text}</Typography.Text>;
        }
        const color = state.tone === 'overdue' ? 'red' : state.tone === 'soon' ? 'orange' : 'green';
        return (
          <div className="flex flex-col gap-1">
            <Tag color={color}>{text}</Tag>
            <Typography.Text type="tertiary" size="small" ellipsis={{ showTooltip: true }}>{detailText}</Typography.Text>
          </div>
        );
      },
    },
    {
      title: t('cases.columns.actions'),
      dataIndex: 'actions',
      width: 150,
      render: (_value, item) => (
        <div className="flex items-center gap-1">
          {canUpdate ? (
            <Button size="small" theme="borderless" onClick={() => openEdit(item)}>
              {t('cases.actions.edit')}
            </Button>
          ) : null}
          {canAssistant ? (
            <Button size="small" theme="borderless" type="primary" onClick={() => openAssistant(item)}>
              {t('cases.actions.assistant')}
            </Button>
          ) : null}
        </div>
      ),
    },
  ];

  return (
    <div className="flex min-w-0 flex-col gap-4">
      <PageHeader
        title={t('cases.title')}
        subtitle={t('cases.subtitle')}
        extra={
          <div className="flex flex-wrap items-center gap-2">
            <Button icon={<IconRefresh />} loading={casesQuery.isFetching} onClick={refresh}>
              {t('cases.actions.refresh')}
            </Button>
            {canCreate ? (
              <Button type="primary" theme="solid" icon={<IconPlus />} onClick={openCreate}>
                {t('cases.actions.create')}
              </Button>
            ) : null}
          </div>
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <Input
          prefix={<IconSearch />}
          value={keywordInput}
          showClear
          placeholder={t('cases.searchPlaceholder')}
          onChange={setKeywordInput}
          style={{ width: 360, maxWidth: '100%' }}
        />
        <Select
          value={stage}
          placeholder={t('cases.stagePlaceholder')}
          showClear
          optionList={LVXU_CASE_STAGES.map((item) => ({ value: item, label: t(`cases.stages.${item}`) }))}
          onChange={(value) => {
            setStage(value === undefined ? undefined : String(value));
            setPage(1);
          }}
          style={{ width: 180 }}
        />
      </div>

      {casesQuery.isError ? (
        <ErrorState kind="error" error={casesQuery.error} showHome={false} onRetry={() => void casesQuery.refetch()} />
      ) : (
        <>
          <div className="min-w-0 overflow-x-auto">
            <Table<LvxuCase>
              columns={columns}
              dataSource={rows}
              rowKey="id"
              loading={casesQuery.isPending}
              pagination={false}
              empty={
                <Empty
                  title={keyword || stage ? t('cases.emptyFilteredTitle') : t('cases.emptyTitle')}
                  description={keyword || stage ? t('cases.emptyFilteredDesc') : t('cases.emptyDesc')}
                />
              }
            />
          </div>
          <div className="flex justify-end">
            <Pagination
              total={total}
              currentPage={page}
              pageSize={PAGE_SIZE}
              showTotal
              onChange={(nextPage) => setPage(nextPage)}
            />
          </div>
        </>
      )}

      <CaseEditDrawer
        visible={drawerOpen}
        caseItem={editingCase}
        onClose={() => setDrawerOpen(false)}
        onSaved={refresh}
      />
    </div>
  );
}
