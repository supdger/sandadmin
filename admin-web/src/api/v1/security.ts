import { adminPost } from '@/lib/adminClient';

export interface SudoConfirmation {
  sudo_until_time: string;
  expires_in: number;
}

/** POST /sudo/confirm — 重输当前账号密码，只提权当前 Cookie 会话。 */
export function confirmSudo(password: string): Promise<SudoConfirmation> {
  return adminPost<SudoConfirmation>('/sudo/confirm', { password });
}

/** 契约 SudoChallengeRequest；target_version/package_sha256 不涉及时置 null。 */
export interface SudoChallengeInput {
  operation: string;
  plugin_code: string;
  target_version?: string | null;
  package_sha256?: string | null;
  request_hash: string;
}

/** 契约 SudoChallengeResponse；挑战本身不含任何凭据。 */
export interface SudoChallenge {
  challenge_id: string;
  methods: string[];
  expires_at: string;
}

/** POST /security/sudo/challenges — 为操作绑定的高危写请求签发一次性挑战。 */
export function createSudoChallenge(input: SudoChallengeInput): Promise<SudoChallenge> {
  return adminPost<SudoChallenge>('/security/sudo/challenges', {
    operation: input.operation,
    plugin_code: input.plugin_code,
    target_version: input.target_version ?? null,
    package_sha256: input.package_sha256 ?? null,
    request_hash: input.request_hash,
  });
}

/** 契约 SudoApprovalToken 里前端用到的部分；sudo_token 只在内存里传给本次重试。 */
export interface SudoApproval {
  approval_id: string;
  sudo_token: string;
  expires_at: string;
}

/** POST /security/sudo/verify — 用密码核验挑战，换单次消费的 X-Sudo-Token。 */
export function verifySudoChallenge(challengeId: string, password: string): Promise<SudoApproval> {
  return adminPost<SudoApproval>('/security/sudo/verify', {
    challenge_id: challengeId,
    method: 'password',
    credential: password,
  });
}
