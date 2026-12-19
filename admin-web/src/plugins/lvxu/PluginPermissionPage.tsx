import type { ReactNode } from 'react';

import { Navigate } from 'react-router';

import { Loading } from '@/components/Loading';
import { hasPermission } from '@/hooks/useCan';
import { useMe } from '@/hooks/useMe';

export function PluginPermissionPage({ permission, children }: { permission: string; children: ReactNode }) {
  const me = useMe();
  if (me.isPending) {
    return <Loading />;
  }
  if (!hasPermission(me.data?.permissions ?? [], permission)) {
    return <Navigate to="/403" replace />;
  }
  return <>{children}</>;
}
