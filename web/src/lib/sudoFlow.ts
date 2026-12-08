import type { AdminApiError } from './adminClient';

/**
 * adminClient 与全局 sudo 弹窗之间的协调口。弹窗只注册一次；
 * 并发撞上的多个高危请求共用同一次验证结果，不叠多个密码框。
 */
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
