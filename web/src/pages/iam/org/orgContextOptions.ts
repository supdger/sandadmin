import type { MeOrgContext, OrgMembership } from '@/api/v1/iam';

/** 从 /me 可选组织字段整理可切换组织；未接入多组织时退化为当前单组织。 */
export function resolveOrganizations(me: MeOrgContext | undefined): OrgMembership[] {
  if (!me) {
    return [];
  }
  const rows = Array.isArray(me.organizations) ? me.organizations : [];
  const usable = rows.filter((org) => org.org_id !== '' && org.status !== 'disabled');
  if (usable.length > 0) {
    return usable;
  }
  if (me.current_org_id) {
    return [{ org_id: me.current_org_id, org_name: me.current_org_id, is_default: true }];
  }
  return [];
}

/** 当前组织优先级：本地已选 > 服务端当前 > 默认组织 > 第一组织。 */
export function resolveCurrentOrgId(me: MeOrgContext | undefined, selectedOrgId: string | null): string | null {
  const orgs = resolveOrganizations(me);
  if (selectedOrgId !== null && orgs.some((org) => org.org_id === selectedOrgId)) {
    return selectedOrgId;
  }
  if (me?.current_org_id && orgs.some((org) => org.org_id === me.current_org_id)) {
    return me.current_org_id;
  }
  return orgs.find((org) => org.is_default)?.org_id ?? orgs[0]?.org_id ?? null;
}
