import { useState, type FormEvent, type JSX } from 'react';

import { Banner, Button, Input, Typography } from '@douyinfe/semi-ui';
import { Link, useSearchParams } from 'react-router';

import { portalLogin, safePortalNext } from '@/api/portal';
import { PortalLayout } from './PortalLayout';

export default function PortalLoginPage(): JSX.Element {
  const [searchParams] = useSearchParams();
  const [tenantCode, setTenantCode] = useState('');
  const [loginName, setLoginName] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const next = safePortalNext(searchParams.get('next'));
  const continuation = searchParams.get('next') === null ? '' : `?next=${encodeURIComponent(next)}`;

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await portalLogin({
        tenant_code: tenantCode.trim(),
        login_name: loginName.trim(),
        password,
      });
      window.location.assign(next);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '登录失败，请稍后重试');
      setSubmitting(false);
    }
  };

  return (
    <PortalLayout title="登录" description="使用 SandIAM 产品用户账号继续">
      <form onSubmit={submit} className="flex flex-col gap-4">
        {error ? <Banner type="danger" closeIcon={null} description={error} /> : null}
        <label className="flex flex-col gap-2">
          <Typography.Text strong>租户代码</Typography.Text>
          <Input value={tenantCode} onChange={setTenantCode} placeholder="请输入租户代码" required />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>登录名</Typography.Text>
          <Input value={loginName} onChange={setLoginName} placeholder="请输入登录名" required />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>密码</Typography.Text>
          <Input type="password" value={password} onChange={setPassword} placeholder="请输入密码" required />
        </label>
        <Button theme="solid" type="primary" htmlType="submit" loading={submitting} block>
          登录
        </Button>
        <div className="flex justify-between text-sm">
          <Link to={`/portal/register${continuation}`}>注册账号</Link>
          <Link to={`/portal/password-reset${continuation}`}>找回密码</Link>
        </div>
      </form>
    </PortalLayout>
  );
}
