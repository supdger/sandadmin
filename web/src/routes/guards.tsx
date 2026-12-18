import { useEffect } from 'react';

import { useQuery } from '@tanstack/react-query';
import { Navigate, Outlet, useLocation, useMatches } from 'react-router';

import { getMe } from '@/api/v1/me';
import { Loading } from '@/components/Loading';
import { hasPermission } from '@/hooks/useCan';
import { ME_QUERY_KEY, useMe } from '@/hooks/useMe';
import { clearToken } from '@/lib/authToken';
import { loginUrl, PATH_FORBIDDEN, PATH_FORCE_CHANGE_PASSWORD } from './paths';

/**
 * Guard for everything behind the shell: `/auth/me` is the only session
 * probe because real login uses an HttpOnly Cookie. Explicit dev login may
 * still carry the legacy Bearer token, which the API client attaches when present.
 */
export function RequireAuth() {
  const location = useLocation();
  const currentPath = location.pathname + location.search;

  const me = useQuery({
    queryKey: ME_QUERY_KEY,
    queryFn: getMe,
    retry: false,
  });

  const authFailed = me.isError;
  useEffect(() => {
    if (authFailed) {
      clearToken();
    }
  }, [authFailed]);

  if (me.isPending) {
    return <Loading fullPage />;
  }

  if (authFailed) {
    return <Navigate to={loginUrl(currentPath)} replace />;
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
