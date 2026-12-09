import type { AdminApiError } from './adminClient';

/** adminClient 与全局 sudo 弹窗之间的协调口；并发请求共用同一次验证。 */
export type SudoApprovalHandler = (error: AdminApiError) => Promise<boolean>;

let handler: SudoApprovalHandler | null = null;
let pendingApproval: Promise<boolean> | null = null;

export function registerSudoApprovalHandler(next: SudoApprovalHandler): () => void {
  handler = next;
  return () => {
    if (handler === next) {
      handler = null;
    }
  };
}

export function hasSudoApprovalHandler(): boolean {
  return handler !== null;
}

export function requestSudoApproval(error: AdminApiError): Promise<boolean> {
  if (handler === null) {
    return Promise.resolve(false);
  }
  if (pendingApproval === null) {
    const activeHandler = handler;
    pendingApproval = Promise.resolve()
      .then(() => activeHandler(error))
      .catch(() => false)
      .finally(() => {
        pendingApproval = null;
      });
  }
  return pendingApproval;
}

/** 测试钩子：避免用例间共享一次未完成验证。 */
export function resetSudoApproval(): void {
  handler = null;
  pendingApproval = null;
}
