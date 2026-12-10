import type { HttpHandler } from 'msw';

/** mock 演示数据只持久化业务记录；令牌、口令和密钥永远不经过这里。 */
export function readStorageJson(key: string): unknown {
  if (typeof window === 'undefined') {
    return undefined;
  }
  try {
    const raw = window.localStorage.getItem(key);
    return raw === null ? undefined : (JSON.parse(raw) as unknown);
  } catch {
    return undefined;
  }
}

export function writeStorageJson(key: string, value: unknown): void {
  if (typeof window === 'undefined') {
    return;
  }
  try {
    window.localStorage.setItem(key, JSON.stringify(value));
  } catch {
    // 浏览器私密模式可能拒绝写入；mock 退化为当页内存态，不影响操作。
  }
}

export function removeStorage(key: string): void {
  if (typeof window === 'undefined') {
    return;
  }
  try {
    window.localStorage.removeItem(key);
  } catch {
    // storage 不可用时不影响测试重置内存态。
  }
}

export function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

export function nullableString(value: unknown): boolean {
  return typeof value === 'string' || value === null;
}

export function replaceArray<T>(target: T[], next: readonly T[]): void {
  target.splice(0, target.length, ...next.map((item) => structuredClone(item)));
}

// 聚合器会拍平每个兄弟文件的 default export——存储辅助模块不贡献 handler。
export default [] satisfies HttpHandler[];
