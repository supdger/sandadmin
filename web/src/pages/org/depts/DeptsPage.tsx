import { useEffect, useMemo, useRef, useState } from 'react';

import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';

import {
  Avatar,
  Button,
  Dropdown,
  Input,
  Modal,
  Select,
  Space,
  Table,
  Toast,
  Tooltip,
  Typography,
} from '@douyinfe/semi-ui';
import { IconPlus, IconSearch } from '@douyinfe/semi-icons';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import type { UserStatus } from '@/api/v1/types';

import { PageHeader } from '@/components/PageHeader';
import { Empty } from '@/components/Empty';
import { useCan } from '@/hooks/useCan';
import { useUrlQuery, type UrlQueryFields } from '@/hooks/useUrlQuery';
import {
  deleteDept,
  deptDeleteCheck,
  getDeptTree,
  updateDept,
  type Dept,
  type DeptDeleteCheck,
} from '@/api/v1/depts';
import { isAdminApiError } from '@/lib/adminClient';
import { StatusTag } from '../shared/StatusTag';
import { OrgErrorState } from '../shared/OrgErrorState';
import { adminErrorMessage } from '@/lib/adminError';
import { AdminCopyButton } from '@/components/AdminErrorNotice';
import { isAdminSystemError } from '@/lib/adminClient';
import {
  defaultExpandedKeys,
  findDeptNode,
  isDescendantOf,
  nextChildSort,
  nextRootSort,
  relocateDept,
} from '../shared/deptTree';
import { DeptFormSheet } from './DeptFormSheet';
import { confirmAction, confirmDanger } from '@/lib/confirmAction';

/** 版本并发冲突：后端 409 或 STALE_VERSION 都按「刚被别人改过」处理。 */
function isStaleWriteError(error: unknown): boolean {
  return isAdminApiError(error) && (error.httpStatus === 409 || error.code === 'STALE_VERSION');
}

const URL_FIELDS: UrlQueryFields = {
  keyword: {},
  status: {},
};

function flattenIds(depts: Dept[]): string[] {
  return depts.flatMap((d) => [d.id, ...flattenIds(d.children)]);
}

export function DeptsPage() {
  const { t } = useTranslation('org');
  const queryClient = useQueryClient();
  const navigate = useNavigate();

  const canCreate = useCan('system:dept:create');
  const canUpdate = useCan('system:dept:update');
  const canDelete = useCan('system:dept:delete');

  const { values, setValues } = useUrlQuery(URL_FIELDS);
  const keyword = (values.keyword as string | undefined) ?? '';
  const status = values.status as UserStatus | undefined;

  const [keywordInput, setKeywordInput] = useState(keyword);
  const lastPushed = useRef(keyword);
  useEffect(() => {
    if (keyword !== lastPushed.current) {
      lastPushed.current = keyword;
      setKeywordInput(keyword);
    }
  }, [keyword]);
  useEffect(() => {
    const timer = setTimeout(() => {
      const next = keywordInput.trim();
      if (next !== keyword) {
        lastPushed.current = next;
        setValues({ keyword: next || undefined });
      }
    }, 300);
    return () => clearTimeout(timer);
  }, [keywordInput, keyword, setValues]);

  const treeQuery = useQuery({
    queryKey: ['v1', 'depts', 'tree', { keyword: keyword || undefined, status }],
    queryFn: () => getDeptTree({ keyword: keyword || undefined, status }),
  });
  const depts = useMemo(() => treeQuery.data?.items ?? [], [treeQuery.data]);

  const allIds = useMemo(() => flattenIds(depts), [depts]);
  const searching = keyword.trim().length > 0;
  const [manualKeys, setManualKeys] = useState<string[] | null>(null);
  const expandedKeys = searching ? allIds : (manualKeys ?? defaultExpandedKeys(depts));

  const onExpand = (expanded: boolean | undefined, record?: Dept | { groupKey: string }) => {
    const id = record && 'id' in record ? record.id : undefined;
    if (!id) {
      return;
    }
    const base = manualKeys ?? defaultExpandedKeys(depts);
    setManualKeys(expanded ? [...new Set([...base, id])] : base.filter((k) => k !== id));
  };

  const [sheetState, setSheetState] = useState<{
    open: boolean;
    mode: 'create' | 'edit' | 'child';
    dept: Dept | null;
  }>({ open: false, mode: 'create', dept: null });

  const invalidateDepts = () => {
    void queryClient.invalidateQueries({ queryKey: ['v1', 'depts'] });
    void queryClient.invalidateQueries({ queryKey: ['v1', 'org', 'dept-options'] });
    void queryClient.invalidateQueries({ queryKey: ['v1', 'users'] });
  };

  const [dragId, setDragId] = useState<string | null>(null);
  const [dropTarget, setDropTarget] = useState<string | null>(null);
  const [dropTop, setDropTop] = useState(false);
  const [moving, setMoving] = useState(false);

  const toastAdminError = (error: unknown, fallback: string) => {
    if (isAdminSystemError(error) && isAdminApiError(error)) {
      Toast.error({
        content: (
          <span>
            {t('common:errors.system.message')} <AdminCopyButton error={error} />
          </span>
        ),
        duration: 8,
      });
      return;
    }
    Toast.error(adminErrorMessage(error, fallback));
  };

  const canDropOn = (targetId: string): boolean => {
    if (!dragId || dragId === targetId || moving) {
      return false;
    }
    return !isDescendantOf(depts, dragId, targetId);
  };

  const treeKey = ['v1', 'depts', 'tree', { keyword: keyword || undefined, status }];

  const moveDept = async (deptId: string, targetParentId: string | null) => {
    const tree = treeQuery.data?.items;
    const dept = tree ? findDeptNode(tree, deptId) : undefined;
    if (!tree || !dept || moving) {
      return;
    }
    if (targetParentId && isDescendantOf(tree, deptId, targetParentId)) {
      Toast.error(t('depts.form.selfDescendant'));
      return;
    }
    const target = targetParentId ? findDeptNode(tree, targetParentId) : undefined;
    if (targetParentId && !target) {
      return;
    }
    const newSort = target ? nextChildSort(target, deptId) : nextRootSort(tree, deptId);
    const prevParentId = dept.parent_id;
    const prevSort = dept.sort;
    const previous = treeQuery.data;

    setMoving(true);
    queryClient.setQueryData(treeKey, { items: relocateDept(tree, deptId, targetParentId, newSort) });
    try {
      await updateDept(deptId, {
        name: dept.name,
        parent_id: targetParentId,
        leader_id: dept.leader_id,
        phone: dept.phone,
        sort: newSort,
        status: dept.status,
        base_version: dept.update_time,
      });
      const moved = targetParentId !== prevParentId;
      Toast.success({
        content: (
          <span>
            {moved
              ? t('depts.form.moved', { name: dept.name })
              : t('depts.form.reordered', { name: dept.name })}{' '}
            <Button
              type="tertiary"
              size="small"
              theme="borderless"
              onClick={() => void undoMove(deptId, prevParentId, prevSort)}
            >
              {t('depts.form.undo')}
            </Button>
          </span>
        ),
        duration: 5,
      });
      invalidateDepts();
    } catch (error) {
      if (previous) {
        queryClient.setQueryData(treeKey, previous);
      }
      if (isStaleWriteError(error)) {
        Toast.warning(t('depts.staleVersion'));
        invalidateDepts();
      } else {
        toastAdminError(error, t('depts.form.moveFailed'));
      }
    } finally {
      setMoving(false);
      setDragId(null);
      setDropTarget(null);
      setDropTop(false);
    }
  };

  const undoMove = async (deptId: string, parentId: string | null, sort: number) => {
    const tree = treeQuery.data?.items;
    const dept = tree ? findDeptNode(tree, deptId) : undefined;
    if (!dept) {
      return;
    }
    try {
      await updateDept(deptId, {
        name: dept.name,
        parent_id: parentId,
        leader_id: dept.leader_id,
        phone: dept.phone,
        sort,
        status: dept.status,
        base_version: dept.update_time,
      });
      Toast.success(t('depts.form.undoDone'));
      invalidateDepts();
    } catch (error) {
      if (isStaleWriteError(error)) {
        Toast.warning(t('depts.staleVersion'));
        invalidateDepts();
      } else {
        toastAdminError(error, t('depts.form.moveFailed'));
      }
    }
  };

  const toggleStatus = (dept: Dept) => {
    const next = dept.status === 'enabled' ? 'disabled' : 'enabled';
    const isDisable = next === 'disabled';
    const confirm = isDisable ? confirmDanger : confirmAction;
    confirm({
      title: t(isDisable ? 'depts.danger.disableTitle' : 'depts.danger.enableTitle', { name: dept.name }),
      content: t(isDisable ? 'depts.danger.disableContent' : 'depts.danger.enableContent'),
      okText: isDisable ? t('depts.danger.disableOk') : t('common.enable'),
      cancelText: t('common.thinkAgain'),
      okType: 'primary',
      onOk: async () => {
        try {
          await updateDept(dept.id, {
            name: dept.name,
            parent_id: dept.parent_id,
            leader_id: dept.leader_id,
            phone: dept.phone,
            sort: dept.sort,
            status: next,
            base_version: dept.update_time,
          });
          Toast.success(
            isDisable
              ? t('depts.danger.doneDisable', { name: dept.name })
              : t('depts.danger.doneEnable', { name: dept.name }),
          );
          invalidateDepts();
        } catch (error) {
          if (isStaleWriteError(error)) {
            Toast.warning(t('depts.staleVersion'));
            invalidateDepts();
            return;
          }
          toastAdminError(error, t('common:errors.system.message'));
        }
      },
    });
  };

  /** 关闭阻断提示后展开这个部门，让人直接处理还在树里的下级。 */
  const revealDeptChildren = (dept: Dept) => {
    const base = manualKeys ?? defaultExpandedKeys(depts);
    setManualKeys([...new Set([...base, dept.id])]);
  };

  /** 还有人或下级的部门不给删除：给出看成员和看下级部门两条路。backendReason 用于后端拦下时原样显示原因。 */
  const showDeleteBlocked = (dept: Dept, check: DeptDeleteCheck | null, backendReason?: string) => {
    const userCount = check?.user_count ?? dept.user_count;
    const childCount = check?.child_count ?? dept.children.length;
    const content =
      backendReason ??
      (userCount > 0 && childCount > 0
        ? t('depts.danger.deleteBlockedBoth', { users: userCount, children: childCount })
        : userCount > 0
          ? t('depts.danger.deleteBlockedUsers', { count: userCount })
          : childCount > 0
            ? t('depts.danger.deleteBlockedChildren', { count: childCount })
            : t('depts.danger.deleteBlockedContent'));
    confirmAction({
      title: t('depts.danger.deleteBlockedTitle', { name: dept.name }),
      content,
      closable: true,
      footer: (
        <div className="flex flex-wrap justify-end gap-2">
          <Button onClick={() => Modal.destroyAll()}>{t('depts.danger.gotIt')}</Button>
          {childCount > 0 ? (
            <Button
              onClick={() => {
                Modal.destroyAll();
                revealDeptChildren(dept);
              }}
            >
              {t('depts.danger.viewChildren', { count: childCount })}
            </Button>
          ) : null}
          {userCount > 0 ? (
            <Button
              type="primary"
              onClick={() => {
                Modal.destroyAll();
                navigate(`/system/user?dept_id=${encodeURIComponent(dept.id)}`);
              }}
            >
              {t('depts.danger.viewUsers', { count: userCount })}
            </Button>
          ) : null}
        </div>
      ),
    });
  };

  const removeDept = async (dept: Dept) => {
    let check: DeptDeleteCheck | null = null;
    try {
      check = await deptDeleteCheck(dept.id);
    } catch (error) {
      toastAdminError(error, t('common:errors.system.message'));
      return;
    }
    if (check.user_count > 0 || check.child_count > 0) {
      showDeleteBlocked(dept, check);
      return;
    }
    const roleNames = check.affected_roles.map((role) => role.name).join('、');
    confirmDanger({
      title: t('depts.danger.deleteTitle', { name: dept.name }),
      content: (
        <div>
          <div>{t('depts.danger.deleteContent')}</div>
          {check.affected_roles.length > 0 ? (
            <div>
              {t('depts.danger.affectedRoleNames', { names: roleNames })}
              <br />
              {t(
                check.affected_roles.length === 1
                  ? 'depts.danger.affectedRoles'
                  : 'depts.danger.affectedRolesMany',
                { count: check.affected_roles.length },
              )}
            </div>
          ) : null}
        </div>
      ),
      okText: t('depts.danger.deleteOk'),
      cancelText: t('common.thinkAgain'),
      okType: 'danger',
      onOk: async () => {
        try {
          await deleteDept(dept.id);
          Toast.success(t('depts.danger.doneDelete', { name: dept.name }));
          invalidateDepts();
        } catch (error) {
          if (isAdminApiError(error) && error.code === 'DEPT_NOT_EMPTY') {
            showDeleteBlocked(dept, check, adminErrorMessage(error, t('depts.danger.deleteBlockedContent')));
            return;
          }
          if (isStaleWriteError(error)) {
            Toast.warning(t('depts.staleVersion'));
            invalidateDepts();
            return;
          }
          toastAdminError(error, t('common:errors.system.message'));
        }
      },
    });
  };

  const [moreOpenId, setMoreOpenId] = useState<string | null>(null);

  const columns: ColumnProps<Dept>[] = [
    {
      title: t('depts.table.name'),
      render: (_: unknown, record: Dept) => (
        // 必须 inline：块级元素会把树形展开箭头挤到上一行。
        <div
          className="inline-flex items-center gap-1 rounded-sm px-1"
          style={
            dropTarget === record.id
              ? { background: 'var(--semi-color-primary-light-default)' }
              : undefined
          }
          onDragOver={(e) => {
            if (canDropOn(record.id)) {
              e.preventDefault();
              e.dataTransfer.dropEffect = 'move';
              setDropTarget(record.id);
            }
          }}
          onDragLeave={() => setDropTarget((cur) => (cur === record.id ? null : cur))}
          onDrop={(e) => {
            e.preventDefault();
            const id = e.dataTransfer.getData('text/plain') || dragId;
            setDropTarget(null);
            if (id) {
              void moveDept(id, record.id);
            }
          }}
        >
          {canUpdate ? (
            <span
              draggable
              onDragStart={(e) => {
                e.dataTransfer.setData('text/plain', record.id);
                e.dataTransfer.effectAllowed = 'move';
                setDragId(record.id);
              }}
              onDragEnd={() => {
                setDragId(null);
                setDropTarget(null);
                setDropTop(false);
              }}
              className="cursor-grab select-none px-1 text-[var(--semi-color-text-2)]"
              title={t('depts.table.dragHint')}
            >
              ⋮⋮
            </span>
          ) : null}
          {canUpdate ? (
            <Button
              type="tertiary"
              size="small"
              theme="borderless"
              onClick={() => setSheetState({ open: true, mode: 'edit', dept: record })}
            >
              <Typography.Text strong ellipsis={{ showTooltip: true }}>
                {record.name}
              </Typography.Text>
            </Button>
          ) : (
            <Typography.Text strong ellipsis={{ showTooltip: true }}>
              {record.name}
            </Typography.Text>
          )}
        </div>
      ),
    },
    {
      title: t('depts.table.leader'),
      width: 144,
      render: (_: unknown, record: Dept) => {
        // leader_status 为 null 表示未设置或负责人已删除，统一按「未设置」显示。
        if (record.leader_status === 'disabled') {
          return (
            <Space spacing={4}>
              <Avatar size="extra-small" src={record.leader_avatar ?? undefined}>
                {(record.leader_name ?? '').slice(0, 1)}
              </Avatar>
              <Typography.Text type="warning" className="whitespace-nowrap">
                {t('common.leaderDisabled')}
              </Typography.Text>
            </Space>
          );
        }
        if (!record.leader_name) {
          return <Typography.Text type="tertiary">{t('common.noLeader')}</Typography.Text>;
        }
        return (
          <Space spacing={4}>
            <Avatar size="extra-small" src={record.leader_avatar ?? undefined}>
              {record.leader_name.slice(0, 1)}
            </Avatar>
            <Typography.Text ellipsis={{ showTooltip: true }}>{record.leader_name}</Typography.Text>
          </Space>
        );
      },
    },
    {
      title: t('depts.table.userCount'),
      width: 64,
      render: (_: unknown, record: Dept) => (
        <Button
          type="tertiary"
          size="small"
          onClick={() => navigate(`/system/user?dept_id=${encodeURIComponent(record.id)}`)}
        >
          {record.user_count}
        </Button>
      ),
    },
    {
      title: t('depts.table.status'),
      width: 90,
      render: (_: unknown, record: Dept) => <StatusTag status={record.status} />,
    },
    {
      title: t('depts.table.actions'),
      width: 180,
      fixed: 'right',
      render: (_: unknown, record: Dept) => {
        const menuItems: {
          key: string;
          name: string;
          danger?: boolean;
          disabled?: boolean;
          hint?: string;
          onClick: () => void;
        }[] = [
          canCreate
            ? {
                key: 'child',
                name: t('depts.addChild'),
                onClick: () => setSheetState({ open: true, mode: 'child', dept: record }),
              }
            : null,
          canUpdate
            ? {
                key: 'toggle',
                name: record.status === 'enabled' ? t('common.disable') : t('common.enable'),
                onClick: () => toggleStatus(record),
              }
            : null,
          canDelete
            ? {
                key: 'delete',
                name: t('common.delete'),
                danger: true,
                onClick: () => void removeDept(record),
              }
            : null,
        ].filter((i): i is NonNullable<typeof i> => i !== null);
        return (
          <Space spacing={4} style={{ whiteSpace: 'nowrap' }}>
            {canUpdate ? (
              <Button
                type="primary"
                size="small"
                theme="borderless"
                onClick={() => setSheetState({ open: true, mode: 'edit', dept: record })}
              >
                {t('common.edit')}
              </Button>
            ) : null}
            {menuItems.length > 0 ? (
              <Dropdown
                trigger="click"
                position="bottomRight"
                visible={moreOpenId === record.id}
                onVisibleChange={(v) => setMoreOpenId(v ? record.id : null)}
                render={
                  <Dropdown.Menu>
                    {menuItems.map((item) => {
                      const entry = (
                        <Dropdown.Item
                          disabled={item.disabled}
                          type={item.danger && !item.disabled ? 'danger' : undefined}
                          onClick={
                            item.disabled
                              ? undefined
                              : () => {
                                  setMoreOpenId(null);
                                  item.onClick();
                                }
                          }
                        >
                          {item.name}
                        </Dropdown.Item>
                      );
                      if (item.disabled && item.hint) {
                        return (
                          <Tooltip key={item.key} content={item.hint} position="left">
                            <span style={{ display: 'block' }}>{entry}</span>
                          </Tooltip>
                        );
                      }
                      return <span key={item.key}>{entry}</span>;
                    })}
                  </Dropdown.Menu>
                }
              >
                <Button type="primary" size="small" theme="borderless">
                  {t('common.more')}
                </Button>
              </Dropdown>
            ) : null}
          </Space>
        );
      },
    },
  ];

  const isFirstLoading = treeQuery.isPending && !treeQuery.data;
  const hasKeyword = keyword.trim().length > 0;
  const hasFilter = hasKeyword || Boolean(status);

  const clearFilters = () => {
    lastPushed.current = '';
    setKeywordInput('');
    setValues({ keyword: undefined, status: undefined });
  };

  return (
    <div className="flex flex-col gap-4">
      <PageHeader
        title={t('depts.title')}
        subtitle={t('depts.subtitle')}
        extra={
          canCreate ? (
            <Button
              theme="solid"
              icon={<IconPlus />}
              onClick={() => setSheetState({ open: true, mode: 'create', dept: null })}
            >
              {t('depts.addDept')}
            </Button>
          ) : undefined
        }
      />

      <div className="flex flex-wrap items-center gap-3">
        <Input
          prefix={<IconSearch />}
          placeholder={t('depts.filters.keywordPlaceholder')}
          value={keywordInput}
          onChange={setKeywordInput}
          showClear
          style={{ width: 260 }}
        />
        <Select
          placeholder={t('depts.filters.statusPlaceholder')}
          value={status}
          showClear
          size="small"
          style={{ width: 126 }}
          onChange={(v) => setValues({ status: (v as UserStatus) || undefined })}
        >
          <Select.Option value="enabled">{t('status.enabled')}</Select.Option>
          <Select.Option value="disabled">{t('status.disabled')}</Select.Option>
        </Select>
        <Button type="tertiary" size="small" onClick={() => void treeQuery.refetch()}>
          {t('common:actions.refresh')}
        </Button>
        {canUpdate ? (
          <>
            <Button type="tertiary" size="small" onClick={() => setManualKeys(allIds)}>
              {t('common.expandAll')}
            </Button>
            <Button
              type="tertiary"
              size="small"
              onClick={() => setManualKeys(defaultExpandedKeys(depts))}
            >
              {t('common.collapseAll')}
            </Button>
          </>
        ) : null}
        {hasFilter ? (
          <Button type="tertiary" size="small" onClick={clearFilters}>
            {t('depts.filters.clear')}
          </Button>
        ) : null}
      </div>

      {canUpdate && dragId ? (
        <div
          className="rounded-md border border-dashed border-[var(--semi-color-primary)] px-3 py-2 text-center"
          style={dropTop ? { background: 'var(--semi-color-primary-light-default)' } : undefined}
          onDragOver={(e) => {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            setDropTop(true);
          }}
          onDragLeave={() => setDropTop(false)}
          onDrop={(e) => {
            e.preventDefault();
            const id = e.dataTransfer.getData('text/plain') || dragId;
            setDropTop(false);
            if (id) {
              void moveDept(id, null);
            }
          }}
        >
          <Typography.Text type="secondary">{t('depts.table.dropToTop')}</Typography.Text>
        </div>
      ) : null}

      {treeQuery.isError || treeQuery.isPaused ? (
        <OrgErrorState
          title={t('depts.loadFailed.title')}
          description={t('depts.loadFailed.description')}
          error={treeQuery.error}
          paused={treeQuery.isPaused}
          onRetry={() => void treeQuery.refetch()}
        />
      ) : isFirstLoading ? (
        <Table<Dept> columns={columns} dataSource={[]} loading rowKey="id" pagination={false} />
      ) : depts.length === 0 ? (
        <Empty
          title={hasFilter ? t('depts.noResult.title') : t('depts.empty.title')}
          description={hasFilter ? t('depts.noResult.description') : t('depts.empty.description')}
        >
          {hasFilter ? (
            <Button onClick={clearFilters}>
              {t('depts.filters.clear')}
            </Button>
          ) : canCreate ? (
            <Button type="primary" onClick={() => setSheetState({ open: true, mode: 'create', dept: null })}>
              {t('depts.addDept')}
            </Button>
          ) : null}
        </Empty>
      ) : (
        <Table<Dept>
          columns={columns}
          dataSource={depts}
          rowKey="id"
          size="default"
          loading={treeQuery.isFetching && !isFirstLoading}
          pagination={false}
          childrenRecordName="children"
          indentSize={24}
          expandedRowKeys={expandedKeys}
          onExpand={onExpand}
          footer={
            <Typography.Text type="secondary" size="small">
              {t('common:list.total', { count: allIds.length })}
            </Typography.Text>
          }
        />
      )}

      <DeptFormSheet
        visible={sheetState.open}
        mode={sheetState.mode}
        dept={sheetState.dept}
        tree={depts}
        onClose={() => setSheetState((s) => ({ ...s, open: false }))}
        onSaved={invalidateDepts}
      />
    </div>
  );
}
