import { useEffect, useMemo, useState, type JSX } from 'react';

import { Banner, Button, Spin, Tag, Typography } from '@douyinfe/semi-ui';
import { useSearchParams } from 'react-router';

import { approveConsent, consentStatus, PortalApiError, type ConsentStatus } from '@/api/portal';
import { PortalLayout } from './PortalLayout';

const SCOPE_LABELS: Record<string, string> = {
  openid: '登录身份',
  profile: '基本资料',
  email: '邮箱地址',
  phone: '手机号码',
  'iam:user:read': '读取用户资料',
  'iam:user:write': '修改用户资料',
  'iam:user:freeze': '冻结本人账号',
  'iam:client:write': '管理应用客户端',
};

function scopeLabel(scope: string): string {
  return SCOPE_LABELS[scope] ?? scope;
}

export default function PortalAuthorizePage(): JSX.Element {
  const [searchParams] = useSearchParams();
  const [status, setStatus] = useState<ConsentStatus | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [submitting, setSubmitting] = useState(false);
  const [loading, setLoading] = useState(true);

  const authorizeQuery = useMemo(() => searchParams.toString(), [searchParams]);
  const continueUrl = `/api/iam/v1/oauth/authorize${authorizeQuery === '' ? '' : `?${authorizeQuery}`}`;

  useEffect(() => {
    let cancelled = false;
    const load = async () => {
      try {
        const result = await consentStatus({
          client_id: searchParams.get('client_id'),
          scope: searchParams.get('scope'),
          redirect_uri: searchParams.get('redirect_uri'),
          state: searchParams.get('state'),
        });
        if (!cancelled) {
          setStatus(result);
          setLoading(false);
        }
      } catch (cause) {
        if (!cancelled) {
          if (cause instanceof PortalApiError && cause.status === 401) {
            const next = `/portal/authorize${authorizeQuery === '' ? '' : `?${authorizeQuery}`}`;
            window.location.assign(`/portal/login?next=${encodeURIComponent(next)}`);
            return;
          }
          setError(cause instanceof Error ? cause.message : '授权信息读取失败');
          setLoading(false);
        }
      }
    };
    void load();
    return () => {
      cancelled = true;
    };
  }, [authorizeQuery, searchParams]);

  const cancel = () => {
    const redirectUri = searchParams.get('redirect_uri');
    if (redirectUri === null || status === null) {
      window.location.assign(continueUrl);
      return;
    }
    const params = new URLSearchParams({ error: 'access_denied' });
    const state = searchParams.get('state');
    if (state !== null) {
      params.set('state', state);
    }
    window.location.assign(`${redirectUri}${redirectUri.includes('?') ? '&' : '?'}${params.toString()}`);
  };

  const approve = async () => {
    if (status === null) {
      return;
    }
    setSubmitting(true);
    setError(null);
    try {
      await approveConsent({
        client_id: status.client_id,
        scope: status.scopes.join(' '),
        ...(searchParams.get('redirect_uri') === null ? {} : { redirect_uri: searchParams.get('redirect_uri') ?? '' }),
        ...(searchParams.get('state') === null ? {} : { state: searchParams.get('state') ?? '' }),
      });
      window.location.assign(continueUrl);
    } catch (cause) {
      setError(cause instanceof Error ? cause.message : '授权失败，请稍后重试');
      setSubmitting(false);
    }
  };

  return (
    <PortalLayout title="授权确认" description="请确认是否把以下权限授予这个应用">
      {loading ? (
        <div className="flex justify-center py-12"><Spin size="large" /></div>
      ) : (
        <div className="flex flex-col gap-5">
          {error ? <Banner type="danger" closeIcon={null} description={error} /> : null}
          {status ? (
            <>
              <div>
                <Typography.Text type="secondary">应用名称</Typography.Text>
                <Typography.Title heading={5} style={{ marginTop: 4 }}>{status.name}</Typography.Title>
                <Typography.Text type="tertiary" size="small">客户端：{status.client_id}</Typography.Text>
              </div>
              <div>
                <Typography.Text strong>申请的权限</Typography.Text>
                <div className="mt-3 flex flex-wrap gap-2">
                  {status.scopes.map((scope) => (
                    <Tag key={scope} color="blue" size="large">{scopeLabel(scope)}</Tag>
                  ))}
                </div>
              </div>
              {!status.consent_required ? (
                <Banner type="info" closeIcon={null} description="这些权限此前已经确认过，可以直接继续。" />
              ) : null}
              <div className="flex gap-3">
                <Button theme="solid" type="primary" onClick={() => void approve()} loading={submitting} block>
                  同意并继续
                </Button>
                <Button type="tertiary" onClick={cancel} block>
                  返回应用
                </Button>
              </div>
            </>
          ) : null}
        </div>
      )}
    </PortalLayout>
  );
}
