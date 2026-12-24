export interface AcceptanceAccount {
  username: string;
  password: string;
}

export const isRealAcceptance = process.env.SAND_ACCEPTANCE_REAL === '1';

export const adminAccount: AcceptanceAccount = {
  username: process.env.SAND_ACCEPTANCE_USERNAME ?? 'admin',
  password: process.env.SAND_ACCEPTANCE_PASSWORD ?? (isRealAcceptance ? '' : 'Admin@123456'),
};

export const viewerAccount: AcceptanceAccount = {
  username: process.env.SAND_ACCEPTANCE_VIEWER_USERNAME ?? 'viewer',
  password: process.env.SAND_ACCEPTANCE_VIEWER_PASSWORD ?? '',
};

export const guestAccount: AcceptanceAccount = {
  username: process.env.SAND_ACCEPTANCE_GUEST_USERNAME ?? 'guest',
  password: process.env.SAND_ACCEPTANCE_GUEST_PASSWORD ?? '',
};

export const installToken = process.env.SAND_ACCEPTANCE_SETUP_TOKEN ?? 'mock-setup-token';
export const testPluginCode = process.env.SAND_ACCEPTANCE_PLUGIN_CODE ?? 'sand-hello';
export const secondPluginCode = process.env.SAND_ACCEPTANCE_SECOND_PLUGIN_CODE ?? 'sand-demo';
export const aiPluginCode = process.env.SAND_ACCEPTANCE_AI_PLUGIN_CODE ?? 'sand-ai';
export const roleUserId = process.env.SAND_ACCEPTANCE_ROLE_TARGET_USER_ID ?? 'u-lisi';

export function missingRealAccount(account: AcceptanceAccount): boolean {
  return isRealAcceptance && account.password === '';
}
