import { useEffect } from 'react';

import { useQuery } from '@tanstack/react-query';
import { Navigate, Outlet, useLocation, useMatches } from 'react-router';

import { getMe } from '@/api/v1/me';
import { ErrorState } from '@/components/ErrorState';
import { Loading } from '@/components/Loading';
import { hasPermission } from '@/hooks/useCan';
import { ME_QUERY_KEY, useMe } from '@/hooks/useMe';
import { AdminApiError } from '@/lib/adminClient';
import { clearToken } from '@/lib/authToken';
import { loginUrl, PATH_FORBIDDEN, PATH_FORCE_CHANGE_PASSWORD } from './paths';

/**
 * Guard for everything behind the shell: unauthenticated → /login (with
 * ?redirect=), must_change_password → /force-change-password. Cookie 会话
 * 不靠本地 token 判断；后端 5xx/断线展示可读错误并可重试。
 */
export function RequireAuth() {
  const location = useLocation();
  const currentPath = location.pathname + location.search;

  const me = useQuery({
    queryKey: ME_QUERY_KEY,
    queryFn: getMe,
    retry: false,
  });

  const unauthenticated =
    me.error instanceof AdminApiError &&
    (me.error.httpStatus === 401 ||
      me.error.code === 'UNAUTHENTICATED' ||
      me.error.code === 'SESSION_EXPIRED');

  useEffect(() => {
    if (unauthenticated && import.meta.env.DEV) {
      clearToken();
    }
  }, [unauthenticated]);

  if (unauthenticated) {
    return <Navigate to={loginUrl(currentPath)} replace />;
  }

  if (me.isPending) {
    return <Loading fullPage />;
  }

  if (me.isError) {
    return (
      <ErrorState
        kind="500"
        error={me.error}
        showHome={false}
        onRetry={() => void me.refetch()}
      />
    );
  }

  if (me.data?.must_change_password && location.pathname !== PATH_FORCE_CHANGE_PASSWORD) {
    return <Navigate to={PATH_FORCE_CHANGE_PASSWORD} replace />;
  }

  return <Outlet />;
}

interface PermissionHandle {
  permission?: string | string[];
}

/**
 * Permission guard inside the shell: `handle.permission` declares the
 * required code(s); `'*'` satisfies everything; failure lands on the
 * bare /403 page. Routes without the metadata pass through.
 */
export function RequirePermission() {
  const matches = useMatches();
  const me = useMe();

  const required = matches.flatMap((match) => {
    const permission = (match.handle as PermissionHandle | undefined)?.permission;
    if (permission === undefined) {
      return [];
    }
    return Array.isArray(permission) ? permission : [permission];
  });

  if (required.length === 0) {
    return <Outlet />;
  }

  // RequireAuth only renders the shell once /me has resolved, so the
  // permission list is already in the query cache here.
  if (me.isPending) {
    return <Loading />;
  }

  if (!hasPermission(me.data?.permissions ?? [], required)) {
    return <Navigate to={PATH_FORBIDDEN} replace />;
  }

  return <Outlet />;
}
