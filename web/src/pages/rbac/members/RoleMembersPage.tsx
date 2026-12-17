import { useState } from 'react';

import { Banner, Button, Tag } from '@douyinfe/semi-ui';
import type { ColumnProps } from '@douyinfe/semi-ui/lib/es/table/interface';
import { useQuery } from '@tanstack/react-query';
import { useTranslation } from 'react-i18next';
import { useNavigate, useParams } from 'react-router';

import { getRole } from '@/api/v1/roles';
import type { UserStatus } from '@/api/v1/types';
import { listUsers, type User } from '@/api/v1/users';
import { AdminErrorNotice } from '@/components/AdminErrorNotice';
import { ListPage } from '@/components/ListPage';
import { Permission } from '@/components/Permission';

function statusTag(status: UserStatus, enabledText: string, disabledText: string) {
  return <Tag color={status === 'enabled' ? 'green' : 'grey'}>{status === 'enabled' ? enabledText : disabledText}</Tag>;
}

/** 角色成员页只读：成员接口没有原子增删或版本条件，不能拿列表快照全量覆盖他人并发撤权。 */
export function RoleMembersPage() {
  const { t } = useTranslation('iam');
  const { roleId = '' } = useParams<{ roleId: string }>();
  const navigate = useNavigate();
  const [page, setPage] = useState(1);
  const [pageSize, setPageSize] = useState(20);

  const role = useQuery({ queryKey: ['rbac', 'role', roleId], queryFn: () => getRole(roleId), enabled: roleId !== '' });
  const members = useQuery({
    queryKey: ['rbac', 'role-members', roleId, page, pageSize],
    queryFn: () => listUsers({ role_id: roleId, page, page_size: pageSize }),
    enabled: roleId !== '',
  });

  const columns: ColumnProps<User>[] = [
    { title: t('members.columnUser'), dataIndex: 'nickname' },
    { title: t('members.columnAccount'), dataIndex: 'username', render: (value) => (typeof value === 'string' && value !== '' ? value : '—') },
    { title: t('members.columnDept'), dataIndex: 'dept_name', render: (value) => (typeof value === 'string' && value !== '' ? value : '—') },
    {
      title: t('members.columnStatus'),
      dataIndex: 'status',
      render: (value) => statusTag(value as UserStatus, t('members.enabled'), t('members.disabled')),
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
          <Banner
            className="w-full"
            type="warning"
            fullMode={false}
            closeIcon={null}
            description={t('members.readonlyNotice')}
          />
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
