import { useEffect, type JSX } from 'react';

import { Banner, Button, Card, Modal, Spin, Tag, Toast, Typography } from '@douyinfe/semi-ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { useNavigate } from 'react-router';

import {
  offlineSession,
  portalLogout,
  PortalApiError,
  revokeAuthorizedApp,
  securityCenter,
  type SecurityCenterResult,
} from '@/api/portal';

function formatTime(value: string | null): string {
  if (value === null || value === '') {
    return '暂无记录';
  }
  const date = new Date(value);
  return Number.isNaN(date.getTime()) ? value : date.toLocaleString('zh-CN', { hour12: false });
}

export default function PortalSecurityCenterPage(): JSX.Element {
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const centerQuery = useQuery<SecurityCenterResult>({
    queryKey: ['portal-security-center'],
    queryFn: securityCenter,
    retry: false,
  });
  const center = centerQuery.data ?? null;
  const error = centerQuery.error instanceof Error ? centerQuery.error.message : null;
  const loading = centerQuery.isPending;

  useEffect(() => {
    if (centerQuery.error instanceof PortalApiError && centerQuery.error.status === 401) {
      navigate(`/portal/login?next=${encodeURIComponent('/portal/security')}`, { replace: true });
    }
  }, [centerQuery.error, navigate]);

  const reload = async () => {
    await queryClient.invalidateQueries({ queryKey: ['portal-security-center'] });
  };

  const offline = (sessionId: string, isCurrent: boolean) => {
    Modal.confirm({
      title: isCurrent ? '退出当前登录？' : '让这个会话下线？',
      content: isCurrent ? '当前浏览器会立即退出登录。' : '这个登录会话会立即失效。',
      okText: '确认',
      cancelText: '取消',
      onOk: async () => {
        await offlineSession(sessionId);
        Toast.success('会话已下线');
        if (isCurrent) {
          navigate('/portal/login', { replace: true });
          return;
        }
        await reload();
      },
    });
  };

  const revoke = (consentId: string, name: string) => {
    Modal.confirm({
      title: `撤销“${name}”的授权？`,
      content: '撤销后，这个应用已拿到的令牌会一起失效。',
      okText: '确认撤销',
      cancelText: '取消',
      onOk: async () => {
        await revokeAuthorizedApp(consentId);
        Toast.success('授权已撤销');
        await reload();
      },
    });
  };

  const logout = async () => {
    try {
      await portalLogout();
    } finally {
      navigate('/portal/login', { replace: true });
    }
  };

  return (
    <div className="min-h-screen bg-slate-50 px-4 py-8">
      <div className="mx-auto flex max-w-4xl flex-col gap-5">
        <div className="flex items-center justify-between">
          <div>
            <Typography.Title heading={3} style={{ margin: 0 }}>个人安全中心</Typography.Title>
            <Typography.Text type="secondary">管理已授权应用和活跃登录会话</Typography.Text>
          </div>
          <Button type="tertiary" onClick={() => void logout()}>退出登录</Button>
        </div>
        {error ? <Banner type="danger" closeIcon={null} description={error} /> : null}
        {loading || center === null ? (
          <div className="flex justify-center py-16"><Spin size="large" /></div>
        ) : (
          <>
            <Card title="账号信息">
              <div className="grid gap-3 md:grid-cols-2">
                <Typography.Text>登录名：{center.user.login_name}</Typography.Text>
                <Typography.Text>昵称：{center.user.display_name}</Typography.Text>
                <Typography.Text>租户：{center.user.tenant_code}</Typography.Text>
                <Typography.Text>邮箱：{center.user.email ?? '未填写'}</Typography.Text>
              </div>
            </Card>
            <Card title="已授权应用">
              {center.authorized_apps.length === 0 ? (
                <Typography.Text type="secondary">暂无已授权应用</Typography.Text>
              ) : (
                <div className="flex flex-col gap-3">
                  {center.authorized_apps.map((app) => (
                    <div key={app.id} className="flex flex-col gap-3 rounded border border-slate-200 p-4 md:flex-row md:items-center md:justify-between">
                      <div>
                        <Typography.Text strong>{app.name}</Typography.Text>
                        <div className="mt-2 flex flex-wrap gap-2">
                          {app.scope.split(' ').filter(Boolean).map((scope) => <Tag key={scope} color="blue">{scope}</Tag>)}
                        </div>
                        <Typography.Text type="tertiary" size="small">授权时间：{formatTime(app.create_time)}</Typography.Text>
                      </div>
                      <Button type="danger" theme="light" onClick={() => revoke(app.id, app.name)}>撤销授权</Button>
                    </div>
                  ))}
                </div>
              )}
            </Card>
            <Card title="活跃会话">
              <div className="flex flex-col gap-3">
                {center.sessions.map((session) => (
                  <div key={session.id} className="flex flex-col gap-3 rounded border border-slate-200 p-4 md:flex-row md:items-center md:justify-between">
                    <div>
                      <div className="flex items-center gap-2">
                        <Typography.Text strong>登录会话</Typography.Text>
                        {session.is_current ? <Tag color="green">当前会话</Tag> : null}
                      </div>
                      <Typography.Text type="secondary" size="small">
                        登录时间：{formatTime(session.auth_time)}；最近活跃：{formatTime(session.last_seen_time)}；过期时间：{formatTime(session.expire_time)}
                      </Typography.Text>
                    </div>
                    <Button type="danger" theme="light" onClick={() => offline(session.id, session.is_current)}>
                      {session.is_current ? '退出当前会话' : '下线'}
                    </Button>
                  </div>
                ))}
              </div>
            </Card>
          </>
        )}
      </div>
    </div>
  );
}
