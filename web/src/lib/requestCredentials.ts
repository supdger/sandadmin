/**
 * Cookie 只在同源 API 上携带；跨源开发联调走 Bearer 兜底时，不把
 * 浏览器凭据送到另一个源（后端 CORS 也不签发 Allow-Credentials）。
 */
export function resolveRequestCredentialMode(url: string): RequestCredentials {
  return new URL(url, window.location.origin).origin === window.location.origin ? 'include' : 'same-origin';
}
