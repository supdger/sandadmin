import { Navigate, useParams } from 'react-router';

export function IamRolePermissionRedirect() {
  const { roleId = '' } = useParams<{ roleId: string }>();
  return <Navigate to={`/system/role/${encodeURIComponent(roleId)}/permission`} replace />;
}

export function IamRoleMembersRedirect() {
  const { roleId = '' } = useParams<{ roleId: string }>();
  return <Navigate to={`/system/role/${encodeURIComponent(roleId)}/members`} replace />;
}
