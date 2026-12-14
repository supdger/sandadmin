import { setupWorker } from 'msw/browser';

import { handlers } from './handlers';
import { notificationControl } from './handlers/personal';

export const worker = setupWorker(...handlers);

// e2e 用 window 开关驱动空页/错误场景；该模块只存在于 mock 构建路径。
if (typeof window !== 'undefined') {
  (window as unknown as { __notificationControl?: typeof notificationControl }).__notificationControl =
    notificationControl;
}
