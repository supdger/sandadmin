/**
 * 操作绑定二次验证的规范化请求体摘要。规范化算法与后端契约一致：
 * 对象键按字典序递归排序，数组顺序保留，JSON 无空白、不转义斜杠与 Unicode，
 * 最后取 sha256 小写 hex。undefined 请求体按空串处理。
 */

export function canonicalJson(value: unknown): string {
  if (value === undefined) {
    return '';
  }
  if (value === null || typeof value === 'number' || typeof value === 'boolean' || typeof value === 'string') {
    return JSON.stringify(value);
  }
  if (Array.isArray(value)) {
    return `[${value.map((item) => (item === undefined ? 'null' : canonicalJson(item))).join(',')}]`;
  }
  if (typeof value === 'object') {
    const entries = Object.keys(value as Record<string, unknown>)
      .sort()
      .filter((key) => (value as Record<string, unknown>)[key] !== undefined)
      .map((key) => `${JSON.stringify(key)}:${canonicalJson((value as Record<string, unknown>)[key])}`);
    return `{${entries.join(',')}}`;
  }
  return '';
}

export async function sha256Hex(text: string): Promise<string> {
  const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(text));
  return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
}

export async function hashRequestBody(body: unknown): Promise<string> {
  return sha256Hex(canonicalJson(body));
}
