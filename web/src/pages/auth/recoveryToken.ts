/** 读取邮件链接 fragment 里的令牌；fragment 不会发给服务端。 */
export function readRecoveryToken(hash: string): string {
  const text = hash.startsWith('#') ? hash.slice(1) : hash;
  const params = new URLSearchParams(text);
  return params.get('token') ?? '';
}

/** 令牌进入内存后立刻清掉地址栏，避免被截图、历史记录或分析工具带走。 */
export function clearRecoveryHash(): void {
  window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}`);
}
