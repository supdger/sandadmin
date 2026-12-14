import { setCurrentOrgId } from './orgContext';

const STORAGE_KEY = 'sandadmin.token';

let sessionEpoch = 0;

function advanceSessionEpoch(): void {
  sessionEpoch = (sessionEpoch + 1) % Number.MAX_SAFE_INTEGER;
}

/** 会话代数随令牌写入/清除递增；查询键消费它，避免跨账号复用身份缓存。 */
export function getAuthSessionEpoch(): number {
  return sessionEpoch;
}

function storage(): Storage | null {
  if (typeof window === 'undefined') {
    return null;
  }
  try {
    return window.localStorage;
  } catch {
    return null;
  }
}

export function getToken(): string | null {
  try {
    const value = storage()?.getItem(STORAGE_KEY) ?? null;
    // 旧版本曾把 "undefined" 字符串写进 storage，按未登录处理并拒绝回读。
    return value !== null && value !== 'undefined' ? value : null;
  } catch {
    return null;
  }
}

// 令牌缺失（含后端响应缺字段导致的 undefined）等价于清令牌；
// 绝不把 "undefined" 字符串写进 storage。
export function setToken(token: string | null | undefined): void {
  advanceSessionEpoch();
  try {
    if (!token) {
      storage()?.removeItem(STORAGE_KEY);
      return;
    }
    storage()?.setItem(STORAGE_KEY, token);
  } catch {
    // storage unavailable — token lives in memory of the caller only
  }
}

export function clearToken(): void {
  advanceSessionEpoch();
  try {
    storage()?.removeItem(STORAGE_KEY);
  } catch {
    // storage unavailable — nothing to clear
  }
  // 组织上下文是会话内状态，退出或会话失效时不能留给下一位登录者。
  setCurrentOrgId(null);
}
