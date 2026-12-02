/** 普通账号路径可选角色：系统/超管/带高危标记的角色一律不出现。 */
export function canUseOrdinaryRole(role: { is_system: boolean; is_super: boolean; is_high_risk?: boolean }): boolean {
  return !role.is_system && !role.is_super && role.is_high_risk !== true;
}
