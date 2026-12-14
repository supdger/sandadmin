import { useState, type FormEvent, type JSX } from 'react';

import { Banner, Button, Input, Typography } from '@douyinfe/semi-ui';
import { Link, useNavigate, useSearchParams } from 'react-router';

import { portalRegister, safePortalNext } from '@/api/portal';
import { PortalLayout } from './PortalLayout';

export default function PortalRegisterPage(): JSX.Element {
  const navigate = useNavigate();
  const [searchParams] = useSearchParams();
  const [tenantCode, setTenantCode] = useState('');
  const [loginName, setLoginName] = useState('');
  const [displayName, setDisplayName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const next = safePortalNext(searchParams.get('next'));
  const loginPath = `/portal/login${searchParams.get('next') === null ? '' : `?next=${encodeURIComponent(next)}`}`;

  const submit = async (event: FormEvent) => {
    event.preventDefault();
    setSubmitting(true);
    setError(null);
    try {
      await portalRegister({
        tenant_code: tenantCode.trim(),
        login_name: loginName.trim(),
        display_name: displayName.trim() || loginName.trim(),
        password,
        ...(email.trim() === '' ? {} : { email: email.trim() }),
      });
      navigate(loginPath, { replace: true });
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '注册失败，请稍后重试');
    } finally {
      setSubmitting(false);
    }
  };

  return (
    <PortalLayout title="注册" description="创建独立的 SandIAM 产品用户账号">
      <form onSubmit={submit} className="flex flex-col gap-4">
        {error ? <Banner type="danger" closeIcon={null} description={error} /> : null}
        <label className="flex flex-col gap-2">
          <Typography.Text strong>租户代码</Typography.Text>
          <Input value={tenantCode} onChange={setTenantCode} placeholder="请输入租户代码" required />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>登录名</Typography.Text>
          <Input value={loginName} onChange={setLoginName} placeholder="字母、数字、点、下划线或短横线" required />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>昵称</Typography.Text>
          <Input value={displayName} onChange={setDisplayName} placeholder="请输入昵称" />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>邮箱（可选）</Typography.Text>
          <Input type="email" value={email} onChange={setEmail} placeholder="请输入邮箱" />
        </label>
        <label className="flex flex-col gap-2">
          <Typography.Text strong>密码</Typography.Text>
          <Input type="password" value={password} onChange={setPassword} placeholder="长度 12 到 128 位" required />
        </label>
        <Button theme="solid" type="primary" htmlType="submit" loading={submitting} block>
          注册
        </Button>
        <div className="text-center text-sm">
          <Link to={loginPath}>已有账号，去登录</Link>
        </div>
      </form>
    </PortalLayout>
  );
}
