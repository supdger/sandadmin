import { adminPost } from '@/lib/adminClient';

export interface SudoConfirmation {
  sudo_until_time: string;
  expires_in: number;
}

/** POST /sudo/confirm — 重输当前账号密码，只提权当前 Cookie 会话。 */
export function confirmSudo(password: string): Promise<SudoConfirmation> {
  return adminPost<SudoConfirmation>('/sudo/confirm', { password });
}
