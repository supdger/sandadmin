/** 当前组织上下文。组织号不是密钥，只用于 X-Org-Id 请求头。 */

const STORAGE_KEY = 'sandadmin.current_org_id';

let currentOrgId: string | null = null;
let loaded = false;

function readStored(): string | null {
  if (typeof window === 'undefined') {
    return null;
  }
  try {
    const value = window.sessionStorage.getItem(STORAGE_KEY);
    return value === null || value.trim() === '' ? null : value;
  } catch {
    return null;
  }
}

export function getCurrentOrgId(): string | null {
  if (!loaded) {
    currentOrgId = readStored();
    loaded = true;
  }
  return currentOrgId;
}

export function setCurrentOrgId(orgId: string | null): void {
  const next = orgId === null || orgId.trim() === '' ? null : orgId;
  currentOrgId = next;
  loaded = true;
  if (typeof window === 'undefined') {
    return;
  }
  try {
    if (next === null) {
      window.sessionStorage.removeItem(STORAGE_KEY);
    } else {
      window.sessionStorage.setItem(STORAGE_KEY, next);
    }
  } catch {
    // 存储不可用时仍保留本次页面内存中的组织上下文。
  }
}

/** 测试钩子：用例间清理模块缓存。 */
export function resetCurrentOrgId(): void {
  currentOrgId = null;
  loaded = false;
}
