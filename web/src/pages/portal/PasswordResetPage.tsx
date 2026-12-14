import { useState, type FormEvent, type JSX } from 'react';

import { Banner, Button, Input, Typography } from '@douyinfe/semi-ui';
import { Link, useSearchParams } from 'react-router';

import { confirmPasswordReset, requestPasswordReset, safePortalNext } from '@/api/portal';
import { PortalLayout } from './PortalLayout';

export default function PortalPasswordResetPage(): JSX.Element {
  const [tenantCode, setTenantCode] = useState('');
  const [loginName, setLoginName] = useState('');
  const [resetToken, setResetToken] = useState('');
  const [password, setPassword] = useState('');
  const [message, setMessage] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [searchParams] = useSearchParams();
  const next = safePortalNext(searchParams.get('next'));
  const loginPath = `/portal/login${searchParams.get('next') === null ? '' : `?next=${encodeURIComponent(next)}`}`;

  const requestTicket = async () => {
    setError(null);
    setMessage(null);
    try {
      await requestPasswordReset({ tenant_code: tenantCode.trim(), login_name: loginName.trim() });
      setMessage('如果账号存在，重置票据已经发出。请输入收到的票据和新密码。');
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '申请失败，请稍后重试');
    }
  };

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    setError(null);
    setMessage(null);
    try {
      await confirmPasswordReset({
        tenant_code: tenantCode.trim(),
        login_name: loginName.trim(),
        reset_token: resetToken.trim(),
        password,
      });
      setMessage('密码已经重置，请返回登录。');
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '重置失败，请检查票据是否有效');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <PortalLayout title="找回密码" description="先申请重置票据，再设置新密码">
      <form onSubmit={submit} className="flex flex-col gap-4">
        {error ? <Banner type="danger" closeIcon={null} description={error} /> : null}
        {message ? <Banner type="success" closeIcon={null} description={message} /> : null}
        <label className="flex flex-col gap-2">
          <Typography.Text strong>租户代码</Typography.Text>
          <Input value={tenantCode} onChange={setTenantCode} placeholder="请输入租户代码" required />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>登录名</Typography.Text>
          <Input value={loginName} onChange={setLoginName} placeholder="请输入登录名" required />
        </label>
        <Button type="tertiary" onClick={() => void requestTicket()} disabled={tenantCode.trim() === '' || loginName.trim() === ''}>
          申请重置票据
        </Button>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>重置票据</Typography.Text>
          <Input value={resetToken} onChange={setResetToken} placeholder="请输入收到的重置票据" required />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>新密码</Typography.Text>
          <Input type="password" value={password} onChange={setPassword} placeholder="请输入新密码" required />
        </label>
        <Button theme="solid" type="primary" htmlType="submit" loading={submitting} block>
          重置密码
        </Button>
        <div className="text-center text-sm">
          <Link to={loginPath}>返回登录</Link>
        </div>
      </form>
    </PortalLayout>
  );
}
