import mitt from 'mitt';

import type { AdminApiError } from './adminClient';

/** 外观变化的具体面：明暗模式 / 主题色 / 布局模式。 */
export type AppearanceKind = 'mode' | 'color' | 'layout';

/**
 * 全局事件表。跨模块、非父子关系的通知都走这里；
 * 新事件先登记到本表再使用，事件名 `<域>:<动作>`。
 */
export type AppEvents = {
  /** adminClient 每个请求的开始/结束；全局 loading 计数消费。 */
  'request:begin': { url: string; method: string };
  'request:end': { url: string; method: string };
  /** 401/会话失效类错误；路由层订阅后跳登录页（带回来地址）。 */
  'session:expired': { message: string };
  /** 契约错误码 SUDO_REQUIRED；全局 sudo 弹窗确认后自动重试原请求。 */
  'sudo:required': {
    error: AdminApiError;
    /** 弹窗监听后同步认领；没人认领时原请求立即按原错误失败。 */
    accept: () => void;
    /** 有一次性 token 时携带重试；token 只用于这一次重试，不持久化。 */
    retry: (sudoToken?: string) => Promise<unknown>;
    cancel: () => void;
    /**
     * 操作绑定二次验证的上下文；存在时弹窗必须走 challenge→verify 拿一次性
     * token 再重试，缺失时走旧的会话级 confirmSudo。
     */
    sudo?: {
      operation: string;
      plugin_code: string;
      target_version?: string | null;
      package_sha256?: string | null;
      request_hash: string;
    };
  };
  /** 主题色、明暗、布局模式变化；图表等需要跟随外观的模块订阅。 */
  'appearance:changed': { kind: AppearanceKind };
};

export const eventBus = mitt<AppEvents>();

/** sudo:required 的事件负载；请求层与全局弹窗共用同一形状。 */
export type SudoRequiredEvent = AppEvents['sudo:required'];

/** 订阅并返回退订函数，配合 useEffect 清理使用。 */
export function onAppEvent<K extends keyof AppEvents>(
  type: K,
  handler: (event: AppEvents[K]) => void,
): () => void {
  eventBus.on(type, handler);
  return () => {
    eventBus.off(type, handler);
  };
}
