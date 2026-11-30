import { messageForErrorCode } from '@/api/errorMessages';
import { AdminApiError } from '@/lib/adminClient';

/**
 * 用户可见的错误文案。业务错误用后端的大白话；并发冲突统一成产品定死的那句，
 * 避免各页各写一套。非 AdminApiError 返回调用方兜底。
 */
export function adminErrorMessage(error: unknown, fallback: string): string {
  if (error instanceof AdminApiError && error.code === 'STALE_VERSION') {
    return messageForErrorCode(error.code);
  }
  return error instanceof AdminApiError ? error.message : fallback;
}

/**
 * 写操作的错误文案：并发冲突（STALE_VERSION）用产品定死的口径，
 * 其余照旧——业务错误展示后端大白话，系统错误展示统一兜底。
 */
export function adminSaveErrorMessage(
  error: unknown,
  fallback: string,
  conflict: string,
): string {
  if (error instanceof AdminApiError && error.code === 'STALE_VERSION') {
    return conflict;
  }
  return adminErrorMessage(error, fallback);
}

const QUERY_CODE_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

/** 6 位客服查询编号；字符集不含 0/1/I/L/O，UUID 请求号会映射成稳定短码。 */
export function queryCodeOf(requestId: string | undefined): string {
  if (requestId && /^[2-9A-HJ-KM-NP-Z]{6}$/.test(requestId)) {
    return requestId;
  }
  const source = requestId || 'local-mock-error';
  let hash = 2166136261;
  let output = '';
  for (let round = 0; round < 6; round += 1) {
    const text = `${source}:${round}`;
    for (let index = 0; index < text.length; index += 1) {
      hash ^= text.charCodeAt(index);
      hash = Math.imul(hash, 16777619);
    }
    output += QUERY_CODE_ALPHABET[(hash >>> 0) % QUERY_CODE_ALPHABET.length];
  }
  return output;
}

/**
 * 「复制查询编号」用的纯文本；只含编号和一句客服提示，不带 URL、堆栈或技术标识。
 */
export function adminProblemReport(error: AdminApiError): string {
  const code = queryCodeOf(error.requestId);
  return `查询编号：${code}。把查询编号告诉客服即可。`;
}
