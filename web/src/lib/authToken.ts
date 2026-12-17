import { eventBus } from './eventBus';
import { setCurrentOrgId } from './orgContext';

const STORAGE_KEY = 'sandadmin.token';

let sessionEpoch = 0;
const sessionEpochListeners = new Set<() => void>();

function advanceSessionEpoch(): void {
  sessionEpoch = (sessionEpoch + 1) % Number.MAX_SAFE_INTEGER;
  for (const listener of sessionEpochListeners) {
    listener();
  }
}

/** React 用 useSyncExternalStore 订阅；令牌变化导致的代数推进会触发重新渲染。 */
export function subscribeAuthSessionEpoch(listener: () => void): () => void {
  sessionEpochListeners.add(listener);
  return () => {
    sessionEpochListeners.delete(listener);
  };
}

/** 401 只在请求发出后的会话代数仍是当前代数时生效。 */
export function isCurrentAuthEpoch(epoch: number): boolean {
  return epoch === sessionEpoch;
}

/** 按共享存储里的最新令牌广播变化；storage 事件本身可能是滞后快照。 */
export function syncTokenFromStorage(): void {
  const token = getToken();
  eventBus.emit('session:token-changed', {
    hasToken: token !== null,
  });
  advanceSessionEpoch();
}

/**
 * 401 返回时先核对本页代数和共享令牌是否都停留在请求发出时；
 * 已被其他标签页换号时只按新令牌同步，不能删除共享新令牌。
 */
export function reconcileSessionExpiry(epoch: number, token: string | null, message: string): void {
  if (!isCurrentAuthEpoch(epoch)) {
    return;
  }
  if (getToken() === token) {
    eventBus.emit('session:expired', { message });
    return;
  }
  syncTokenFromStorage();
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
    return value !== null && value !== '' && value !== 'undefined' ? value : null;
  } catch {
    return null;
  }
}

// 令牌缺失（含后端响应缺字段导致的 undefined）等价于清令牌；
// 绝不把 "undefined" 字符串写进 storage。
export function setToken(token: string | null | undefined): void {
  try {
    if (!token) {
      storage()?.removeItem(STORAGE_KEY);
    } else {
      storage()?.setItem(STORAGE_KEY, token);
    }
  } catch {
    // storage unavailable — token lives in memory of the caller only
  }
  advanceSessionEpoch();
}

export function clearToken(): void {
  try {
    storage()?.removeItem(STORAGE_KEY);
  } catch {
    // storage unavailable — nothing to clear
  }
  // 组织上下文是会话内状态，退出或会话失效时不能留给下一位登录者。
  setCurrentOrgId(null);
  advanceSessionEpoch();
}

if (typeof window !== 'undefined') {
  window.addEventListener('storage', (event: StorageEvent) => {
    if (event.key !== STORAGE_KEY && event.key !== null) {
      return;
    }
    if (event.key === STORAGE_KEY && event.oldValue === event.newValue) {
      return;
    }
    syncTokenFromStorage();
  });
}
