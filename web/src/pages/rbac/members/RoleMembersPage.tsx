import { useState } from 'react';

import { Button, Card, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams } from 'react-router';

import { getRole } from '@/api/v1/roles';
import type { Id, UserStatus } from '@/api/v1/types';
import { assignUserRoles, getUser, listUsers, type User } from '@/api/v1/users';
import { AdminErrorNotice } from '@/components/AdminErrorNotice';
import { ListPage } from '@/components/ListPage';
import { UserSelect } from '@/components/form/UserSelect';
import { useCan } from '@/hooks/useCan';
import { adminErrorMessage } from '@/lib/adminError';
import { confirmDanger } from '@/lib/confirmAction';
import { Permission } from '@/components/Permission';

function statusTag(status: UserStatus, enabledText: string, disabledText: string) {
  return <Tag color={status === 'enabled' ? 'green' : 'grey'}>{status === 'enabled' ? enabledText : disabledText}</Tag>;
}

/** 角色成员授权页：查看当前成员、加入成员、移除成员。 */
export function RoleMembersPage() {
  const { t } = useTranslation('iam');
  const { roleId = '' } = useParams<{ roleId: string }>();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const canAssign = useCan('system:user:assign-role');
  const [selectedUserId, setSelectedUserId] = useState<Id>();
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(20);

  const role = useQuery({ queryKey: ['rbac', 'role', roleId], queryFn: () => getRole(roleId), enabled: roleId !== '' });
  const members = useQuery({
    queryKey: ['rbac', 'role-members', roleId, page, pageSize],
    queryFn: () => listUsers({ role_id: roleId, page, page_size: pageSize }),
    enabled: roleId !== '',
  });

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['rbac', 'role-members', roleId] });
    void queryClient.invalidateQueries({ queryKey: ['rbac', 'role', roleId] });
  };

  const addMember = useMutation({
    mutationFn: async (userId: Id) => {
      const detail = await getUser(userId);
      const nextRoleIds = Array.from(new Set([...detail.roles.map((item) => item.id), roleId]));
      await assignUserRoles(userId, nextRoleIds);
    },
    onSuccess: () => {
      Toast.success(t('members.added'));
      setSelectedUserId(undefined);
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('members.saveFailed'))),
  });

  const removeMember = useMutation({
    mutationFn: async (user: User) => {
      await assignUserRoles(user.id, user.role_ids.filter((id) => id !== roleId));
    },
    onSuccess: () => {
      Toast.success(t('members.removed'));
      refresh();
    },
    onError: (error) => Toast.error(adminErrorMessage(error, t('members.saveFailed'))),
  });

  const confirmRemove = (user: User) => {
    confirmDanger({
      title: t('members.removeTitle', { name: user.nickname }),
      content: t('members.removeBody', { role: role.data?.name ?? '' }),
      okText: t('members.remove'),
      cancelText: t('common:actions.cancel'),
      onOk: () => removeMember.mutate(user),
    });
  };

  const columns: ColumnProps<User>[] = [
    { title: t('members.columnUser'), dataIndex: 'nickname' },
    { title: t('members.columnAccount'), dataIndex: 'username', render: (value) => (typeof value === 'string' && value !== '' ? value : '—') },
    { title: t('members.columnDept'), dataIndex: 'dept_name', render: (value) => (typeof value === 'string' && value !== '' ? value : '—') },
    {
      title: t('members.columnStatus'),
      dataIndex: 'status',
      render: (value) => statusTag(value as UserStatus, t('members.enabled'), t('members.disabled')),
    },
    {
      title: t('members.columnActions'),
      width: 120,
      render: (_value, user) =>
        user ? (
          <Permission code="system:user:assign-role">
            <Button size="small" type="danger" theme="light" onClick={() => confirmRemove(user)}>
              {t('members.remove')}
            </Button>
          </Permission>
        ) : null,
    },
  ];

  if (role.isError) {
    return <AdminErrorNotice error={role.error} onRetry={() => void role.refetch()} />;
  }

  return (
    <div className="flex flex-col gap-4">
      <ListPage
        title={t('members.title', { name: role.data?.name ?? '' })}
        subtitle={t('members.subtitle')}
        toolbar={
          <Permission code="system:role:permission:index">
            <Button theme="light" onClick={() => navigate(`/system/role/${encodeURIComponent(roleId)}/permission`)}>
              {t('members.goPermissions')}
            </Button>
          </Permission>
        }
        filters={
          <Card className="w-full" bodyStyle={{ padding: 12 }}>
            <div className="flex flex-wrap items-center gap-2">
              <Typography.Text strong size="small">{t('members.addUser')}</Typography.Text>
              <UserSelect value={selectedUserId} onChange={(value) => setSelectedUserId(typeof value === 'string' ? value : undefined)} enabledOnly />
              <Permission code="system:user:assign-role">
                <Button
                  type="primary"
                  theme="solid"
                  disabled={!selectedUserId || !canAssign}
                  loading={addMember.isPending}
                  onClick={() => selectedUserId && addMember.mutate(selectedUserId)}
                >
                  {t('members.add')}
                </Button>
              </Permission>
            </div>
          </Card>
        }
        columns={columns}
        dataSource={members.data?.items ?? []}
        loading={members.isPending}
        pagination={{
          page,
          pageSize,
          total: members.data?.total ?? 0,
          onChange: (nextPage, nextSize) => {
            setPage(nextPage);
            setPageSize(nextSize);
          },
        }}
      />
      <div>
        <Button theme="borderless" onClick={() => navigate('/system/role')}>
          {t('members.backRoles')}
        </Button>
      </div>
    </div>
  );
}
