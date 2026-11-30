import type { ApiError } from './apiClient';
import { queryCodeOf } from './adminError';

/** 「复制查询编号」的纯文本；只含编号和一句客服提示，不带 URL、堆栈或技术标识。 */
export function buildProblemReport(error: ApiError): string {
  const code = queryCodeOf(error.requestId);
  return `查询编号：${code}。把查询编号告诉客服即可。`;
}
