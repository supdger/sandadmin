import { useEffect, useMemo, useRef, useState } from 'react';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';

import {
  Avatar,
  Button,
  Input,
  Pagination,
  Select,
  Space,
  Table,
  Tag,
  Tooltip,
  Tree,
  TreeSelect,
  Typography,
} from '@douyinfe/semi-ui';
import { IconPlus, IconSearch } from '@douyinfe/semi-icons';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';

import { PageHeader } from '@/components/PageHeader';
import { Empty } from '@/components/Empty';
import { useCan } from '@/hooks/useCan';
import { useUrlQuery, type UrlQueryFields } from '@/hooks/useUrlQuery';
import {
  listUsers,
  type User,
} from '@/api/v1/users';
import { formatRelativeTime } from '@/lib/format';
import { DictLabel } from '@/components/dict/DictLabel';
import { DictSelect } from '@/components/dict/DictSelect';
import { StatusTag } from '../shared/StatusTag';
import { OrgErrorState } from '../shared/OrgErrorState';
import {
  useRoleOptions,
  useEnabledPostOptions,
  useUserDeptTree,
} from '../shared/useOrgOptions';
import { useViewportWidth } from '../shared/useViewportWidth';
import type { DeptTreeOption } from '../shared/deptTree';
import { UserFormSheet } from './UserFormSheet';
import { canUseOrdinaryRole } from './ordinaryRole';

const URL_FIELDS: UrlQueryFields = {
  keyword: {},
  status: {},
  dept_id: {},
  role_id: {},
  post_id: {},
  page: { kind: 'number', defaultValue: 1 },
  page_size: { kind: 'number', defaultValue: 20 },
  create: {},
};

// 操作列只保留一个文字按钮，压缩按钮内边距后 56px 列宽足够。
const ACTION_BUTTON_STYLE = { padding: '0 4px' } as const;
// 1280px 展开部门栏后表格约 776px；用 Semi 的单元格钩子压缩 padding，
// 让 8 列真实放下，而不是用 overflow 把列藏起来。
const COMPACT_CELL_PROPS = { style: { padding: '8px 8px' } } as const;

interface DeptPanelNode {
  key: string;
  value: string;
  label: string;
  children?: DeptPanelNode[];
}

function toPanelNodes(nodes: DeptTreeOption[]): DeptPanelNode[] {
  return nodes.map((n) => ({
    key: n.value,
    value: n.value,
    label: n.label,
    children: n.children?.length ? toPanelNodes(n.children) : undefined,
  }));
}

/** 关键词过滤：保留命中节点和它的祖先路径（命中节点的子级仍按关键词过滤）。 */
function filterPanelNodes(nodes: DeptPanelNode[], keyword: string): DeptPanelNode[] {
  if (!keyword) {
    return nodes;
  }
  const result: DeptPanelNode[] = [];
  for (const node of nodes) {
    const children = node.children?.length ? filterPanelNodes(node.children, keyword) : undefined;
    if (node.label.includes(keyword) || (children && children.length > 0)) {
      result.push({ ...node, children: children?.length ? children : undefined });
    }
  }
  return result;
}

function collectKeys(nodes: DeptPanelNode[]): string[] {
  return nodes.flatMap((n) => [n.key, ...collectKeys(n.children ?? [])]);
}

/** 默认展开前两层：根节点 + 每个根的直接子级。 */
function firstTwoLevelKeys(nodes: DeptPanelNode[]): string[] {
  const keys: string[] = [];
  for (const node of nodes) {
    keys.push(node.key);
    for (const child of node.children ?? []) {
      keys.push(child.key);
    }
  }
  return keys;
}

export function UsersPage() {
  const { t } = useTranslation('org');
  const queryClient = useQueryClient();
  const viewportWidth = useViewportWidth();

  const canCreate = useCan('system:user:create');
  const canUpdate = useCan('system:user:update');

  const { values, setValues } = useUrlQuery(URL_FIELDS);
  const keyword = (values.keyword as string | undefined) ?? '';
  const status = values.status as string | undefined;
  const deptId = values.dept_id as string | undefined;
  const roleId = values.role_id as string | undefined;
  const postId = values.post_id as string | undefined;
  const page = (values.page as number) ?? 1;
  const pageSize = (values.page_size as number) ?? 20;

  const [keywordInput, setKeywordInput] = useState(keyword);
  const lastPushedKeyword = useRef<string | undefined>(undefined);
  useEffect(() => {
    if (keyword !== lastPushedKeyword.current) {
      lastPushedKeyword.current = keyword;
      setKeywordInput(keyword);
    }
  }, [keyword]);
  useEffect(() => {
    const timer = setTimeout(() => {
      const next = keywordInput.trim();
      if (next !== keyword) {
        lastPushedKeyword.current = next;
        setValues({ keyword: next || undefined, page: 1 });
      }
    }, 300);
    return () => clearTimeout(timer);
  }, [keywordInput, keyword, setValues]);

  const hasFilters = Boolean(keyword || status || deptId || roleId || postId);

  const clearFilters = () => {
    lastPushedKeyword.current = '';
    setKeywordInput('');
    setValues({
      keyword: undefined,
      status: undefined,
      dept_id: undefined,
      role_id: undefined,
      post_id: undefined,
      page: 1,
    });
  };

  const usersQuery = useQuery({
    queryKey: [
      'v1',
      'users',
      'list',
      { keyword, status, dept_id: deptId, role_id: roleId, post_id: postId, page, page_size: pageSize },
    ],
    queryFn: () =>
      listUsers({
        keyword: keyword || undefined,
        status,
        dept_id: deptId,
        role_id: roleId,
        post_id: postId,
        page,
        page_size: pageSize,
      }),
    placeholderData: (prev) => prev,
  });
  const users = usersQuery.data?.items ?? [];
  const total = usersQuery.data?.total ?? 0;

  const rolesQuery = useRoleOptions();
  const postsQuery = useEnabledPostOptions();
  const deptTreeQuery = useUserDeptTree();
  const roleById = useMemo(
    () => new Map((rolesQuery.data?.items ?? []).map((role) => [role.id, role])),
    [rolesQuery.data],
  );

  const [panelOpen, setPanelOpen] = useState(() => viewportWidth >= 1600);
  const [deptKeyword, setDeptKeyword] = useState('');
  // 手动展开记录；搜索时全部可见节点展开，不写回。
  const [manualKeys, setManualKeys] = useState<string[] | null>(null);

  const allDeptNodes = useMemo<DeptPanelNode[]>(() => {
    const children = toPanelNodes(deptTreeQuery.data?.options ?? []);
    return [
      {
        key: '__all__',
        value: '__all__',
        label: t('users.deptPanel.allDepts'),
        children: children.length ? children : undefined,
      },
    ];
  }, [deptTreeQuery.data, t]);

  const visibleDeptNodes = useMemo(
    () => filterPanelNodes(allDeptNodes, deptKeyword.trim()),
    [allDeptNodes, deptKeyword],
  );

  const deptSearching = deptKeyword.trim().length > 0;
  const expandedKeys = deptSearching
    ? collectKeys(visibleDeptNodes)
    : (manualKeys ?? firstTwoLevelKeys(visibleDeptNodes));

  const selectedDeptKey = deptId ?? '__all__';

  const onDeptSelect = (key: string, selected: boolean) => {
    if (!selected) {
      return;
    }
    setValues({ dept_id: key === '__all__' ? undefined : key, page: 1 });
  };

  const [sheetOpen, setSheetOpen] = useState(false);
  const [sheetMode, setSheetMode] = useState<'create' | 'edit'>('create');
  const [editingUser, setEditingUser] = useState<User | null>(null);
  const invalidateUsers = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'users'] });
    void queryClient.invalidateQueries({ queryKey: ['v1', 'org', 'user-options'] });
    // 成员增删改会变动部门人数和工作台汇总，一并刷新。
    void queryClient.invalidateQueries({ queryKey: ['v1', 'depts'] });
    void queryClient.invalidateQueries({ queryKey: ['v1', 'org', 'dept-options'] });
    void queryClient.invalidateQueries({ queryKey: ['v1', 'workbench-users'] });
  };

  const openCreate = () => {
    setSheetMode('create');
    setEditingUser(null);
    setSheetOpen(true);
  };
  const openEdit = (user: User) => {
    setSheetMode('edit');
    setEditingUser(user);
    setSheetOpen(true);
  };

  useEffect(() => {
    if (values.create !== '1' || !canCreate) return undefined;
    const timer = window.setTimeout(() => {
      openCreate();
      setValues({ create: undefined });
    }, 0);
    return () => window.clearTimeout(timer);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [values.create, canCreate]);

  const columns: ColumnProps<User>[] = [
    {
      title: t('users.table.name'),
      width: 86,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => (
        <div className="flex items-center gap-2">
          <Avatar size="extra-small" src={record.avatar ?? undefined}>{record.nickname.slice(0, 1)}</Avatar>
          <Typography.Text strong ellipsis={{ showTooltip: true }}>{record.nickname}</Typography.Text>
        </div>
      ),
    },
    {
      title: t('users.table.loginName'),
      width: 86,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => (
        <Typography.Text type="secondary" ellipsis={{ showTooltip: true }}>
          {record.username ?? '—'}
        </Typography.Text>
      ),
    },
    {
      title: t('users.table.deptPost'),
      width: 120,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => (
        <div className="min-w-0">
          <Typography.Text ellipsis={{ showTooltip: true }}>{record.dept_name ?? '—'}</Typography.Text>
          <div>
            <Typography.Text type="secondary" size="small" ellipsis={{ showTooltip: true }}>
              {record.post_name ?? t('common.unset')}
            </Typography.Text>
          </div>
        </div>
      ),
    },
    {
      title: t('users.table.roles'),
      width: 105,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => {
        if (record.role_names.length === 0) return <Typography.Text type="secondary">—</Typography.Text>;
        const shown = record.role_names.slice(0, 2);
        const overflow = record.role_names.length - shown.length;
        return (
          <Space spacing={4} wrap>
            {shown.map((name, index) => <Tag key={record.role_ids[index] ?? name} size="small">{name}</Tag>)}
            {overflow > 0 ? (
              <Tooltip content={record.role_names.join('、')}>
                <Typography.Text type="secondary" size="small">{t('users.table.moreRoles', { count: overflow })}</Typography.Text>
              </Tooltip>
            ) : null}
          </Space>
        );
      },
    },
    {
      title: t('users.table.mfa'),
      width: 104,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => {
        const enabled = record.mfa_enabled ?? record.is_admin;
        return enabled ? <Tag color="green">{t('users.mfa.bound')}</Tag> : <Tag>{t('users.mfa.unbound')}</Tag>;
      },
    },
    {
      title: t('users.table.lastEnter'),
      width: 104,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => (
        <Typography.Text type="secondary">
          {record.last_login_time ? formatRelativeTime(record.last_login_time) : t('users.table.neverLogin')}
        </Typography.Text>
      ),
    },
    {
      title: t('users.table.status'),
      width: 56,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => (
        // 状态文案与筛选共用「用户状态」字典口径；字典不可用或值对不上时回退到启停标签。
        <DictLabel
          code="user_state"
          value={record.status}
          fallback={<StatusTag status={record.status} />}
        />
      ),
    },
    {
      title: t('users.table.actions'),
      width: 56,
      onHeaderCell: () => COMPACT_CELL_PROPS,
      onCell: () => COMPACT_CELL_PROPS,
      render: (_: unknown, record: User) => {
        const isRisky = record.role_ids.some((id) => {
          const role = roleById.get(id);
          return !role || !canUseOrdinaryRole(role);
        });
        const isManagedAdmin = record.is_admin || record.is_super || isRisky;
        return canUpdate && !isManagedAdmin ? (
          <Button type="primary" size="small" theme="borderless" style={ACTION_BUTTON_STYLE} onClick={() => openEdit(record)}>
            {t('users.table.edit')}
          </Button>
        ) : (
          <Tooltip content={t('users.adminOutOfScope')}>
            <Typography.Text type="secondary" size="small">—</Typography.Text>
          </Tooltip>
        );
      },
    },  ];

  const isFirstLoading = usersQuery.isPending && !usersQuery.data;

  return (
    <div className="flex gap-4">
      {panelOpen ? (
        <aside className="flex w-[200px] shrink-0 flex-col gap-2">
          <Input
            prefix={<IconSearch />}
            placeholder={t('users.deptPanel.searchPlaceholder')}
            value={deptKeyword}
            onChange={setDeptKeyword}
            showClear
          />
          <div className="max-h-[560px] overflow-auto rounded-md border border-[var(--semi-color-border)] p-2">
            {deptTreeQuery.isPending ? (
              <Typography.Text type="secondary">{t('common:loading')}</Typography.Text>
            ) : (
              <Tree
                treeData={visibleDeptNodes}
                value={selectedDeptKey}
                expandedKeys={expandedKeys}
                onSelect={onDeptSelect}
                onExpand={(keys) => {
                  if (!deptSearching) {
                    setManualKeys(keys as string[]);
                  }
                }}
                emptyContent={t('users.deptPanel.allDepts')}
              />
            )}
          </div>
        </aside>
      ) : null}

      <div className="flex min-w-0 flex-1 flex-col gap-4">
        <PageHeader
          title={t('users.title')}
          subtitle={t('users.subtitle')}
          extra={
            <Space wrap>
              <Button type="tertiary" size="small" onClick={() => setPanelOpen((v) => !v)}>
                {panelOpen ? t('users.deptPanel.hide') : t('users.deptPanel.show')}
              </Button>
              {canCreate ? (
                <Button theme="solid" icon={<IconPlus />} onClick={openCreate}>
                  {t('users.addUser')}
                </Button>
              ) : null}
            </Space>
          }
        />

        <div className="flex flex-wrap items-center gap-3">
          <Input
            prefix={<IconSearch />}
            placeholder={t('users.filters.keywordPlaceholder')}
            value={keywordInput}
            onChange={setKeywordInput}
            showClear
            style={{ width: 260 }}
          />
          <DictSelect
            code="user_state"
            placeholder={t('users.filters.statusPlaceholder')}
            value={status ?? null}
            onChange={(v) =>
              setValues({ status: typeof v === 'string' && v ? v : undefined, page: 1 })
            }
            style={{ width: 140 }}
          />
          <Select
            placeholder={t('users.filters.rolePlaceholder')}
            showClear
            filter
            value={roleId}
            onChange={(v) => setValues({ role_id: (v as string) || undefined, page: 1 })}
            optionList={(rolesQuery.data?.items ?? []).map((r) => ({
              value: r.id,
              label: r.name,
              disabled: r.status === 'disabled',
            }))}
            style={{ width: 160 }}
          />
          {!panelOpen ? (
            <TreeSelect
              placeholder={t('users.filters.deptPlaceholder')}
              showClear
              filterTreeNode
              value={deptId}
              onChange={(v) => setValues({ dept_id: (v as string) || undefined, page: 1 })}
              treeData={deptTreeQuery.data?.options ?? []}
              style={{ width: 180 }}
            />
          ) : null}
          <Select
            placeholder={t('users.filters.postPlaceholder')}
            showClear
            filter
            value={postId}
            onChange={(v) => setValues({ post_id: (v as string) || undefined, page: 1 })}
            optionList={(postsQuery.data?.items ?? []).map((p) => ({ value: p.id, label: p.name }))}
            style={{ width: 160 }}
          />
          {hasFilters ? (
            <Button type="tertiary" size="small" onClick={clearFilters}>
              {t('users.filters.clear')}
            </Button>
          ) : null}
        </div>



        {usersQuery.isError || usersQuery.isPaused ? (
          <OrgErrorState
            title={t('users.loadFailed.title')}
            description={t('users.loadFailed.description')}
            error={usersQuery.error}
            paused={usersQuery.isPaused}
            onRetry={() => void usersQuery.refetch()}
          />
        ) : isFirstLoading ? (
          <Table<User> columns={columns} dataSource={[]} loading rowKey="id" pagination={false} size="small" />
        ) : users.length === 0 ? (
          <Empty
            title={
              deptId && !keyword && !status && !roleId && !postId
                ? t('users.emptyDept.title')
                : hasFilters
                  ? t('users.noResult.title')
                  : t('users.empty.title')
            }
            description={hasFilters && !deptId ? t('users.noResult.description') : t('users.empty.description')}
          >
            {deptId && !keyword && !status && !roleId && !postId ? (
              canCreate ? <Button type="primary" onClick={openCreate}>{t('users.emptyDept.createHere')}</Button> : null
            ) : hasFilters ? (
              <Button onClick={clearFilters}>{t('users.filters.clear')}</Button>
            ) : canCreate ? (
              <Button type="primary" onClick={openCreate}>{t('users.addUser')}</Button>
            ) : null}
          </Empty>
        ) : (
          <>
            <Table<User>
              columns={columns}
              dataSource={users}
              rowKey="id"
              size="small"
              loading={usersQuery.isFetching && !isFirstLoading}
              pagination={false}
            />
            {total > pageSize || page > 1 ? (
              <div className="flex justify-end">
                <Pagination
                  total={total}
                  currentPage={page}
                  pageSize={pageSize}
                  pageSizeOpts={[10, 20, 50, 100]}
                  onChange={(p, ps) => setValues({ page: p, page_size: ps })}
                  showTotal
                  showSizeChanger
                />
              </div>
            ) : null}
          </>
        )}
      </div>

      <UserFormSheet
        // 关闭态 key 需与同页其它弹窗区分，避免兄弟节点 key 重复告警。
        key={sheetOpen ? `${sheetMode}-${editingUser?.id ?? 'new'}` : 'user-sheet-closed'}
        visible={sheetOpen}
        mode={sheetMode}
        user={editingUser}
        defaultDeptId={deptId}
        onClose={() => setSheetOpen(false)}
        onSaved={invalidateUsers}
      />
    </div>
  );
}
