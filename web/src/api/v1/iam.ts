import type { User } from './users';

/** 多组织成员信息。后端多组织实现落地前，/me 可能没有该字段。 */
export interface OrgMembership {
  org_id: string;
  org_name: string;
  status?: 'enabled' | 'disabled';
  is_default?: boolean;
}

export interface MeOrgContext extends User {
  current_org_id?: string | null;
  organizations?: OrgMembership[];
}
