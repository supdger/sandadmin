import { Navigate, useParams } from 'react-router';

export function RolePermissionRedirect() {
  const { roleId = '' } = useParams<{ roleId: string }>();
  return <Navigate to={`/system/role/${encodeURIComponent(roleId)}/permission`} replace />;
}

export function RoleMembersRedirect() {
  const { roleId = '' } = useParams<{ roleId: string }>();
  return <Navigate to={`/system/role/${encodeURIComponent(roleId)}/members`} replace />;
}
