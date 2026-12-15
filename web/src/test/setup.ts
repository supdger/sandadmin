import '@testing-library/jest-dom/vitest';
import { cleanup } from '@testing-library/react';
import { afterAll, afterEach, beforeAll, vi } from 'vitest';

import { server } from '@/mocks/server';


// Node's built-in `localStorage` global is inert without a backing file and
// blocks jsdom's from being injected into the test environment. Install a
// functional in-memory Storage so app code gets real semantics.
class MemoryStorage implements Storage {
  private readonly map = new Map<string, string>();

  get length(): number {
    return this.map.size;
  }

  clear(): void {
    this.map.clear();
  }

  getItem(key: string): string | null {
    return this.map.has(key) ? this.map.get(key)! : null;
  }

  key(index: number): string | null {
    return [...this.map.keys()][index] ?? null;
  }

  removeItem(key: string): void {
    this.map.delete(key);
  }

  setItem(key: string, value: string): void {
    this.map.set(key, String(value));
  }
}

if (typeof globalThis.localStorage?.setItem !== 'function') {
  Object.defineProperty(globalThis, 'localStorage', {
    value: new MemoryStorage(),
    configurable: true,
    writable: true,
  });
}

// jsdom has no canvas implementation; Semi's Lottie import touches 2d
// context at module load. Stub it with a permissive no-op context.
if (typeof HTMLCanvasElement !== 'undefined') {
  const makeContextStub = (): object => {
    const target: Record<string | symbol, unknown> = {};
    return new Proxy(target, {
      get(t, prop) {
        if (!(prop in t)) {
          t[prop] = () => makeContextStub();
        }
        return t[prop];
      },
    });
  };
  (HTMLCanvasElement.prototype as { getContext: unknown }).getContext = () =>
    makeContextStub();
}

// jsdom has no layout engine: Range geometry APIs used by Semi Typography
// ellipsis do not exist. Provide zero-sized no-ops.
const zeroRect = {
  x: 0,
  y: 0,
  top: 0,
  right: 0,
  bottom: 0,
  left: 0,
  width: 0,
  height: 0,
  toJSON: () => ({}),
} as DOMRect;

const emptyRects = {
  length: 0,
  item: () => null,
  [Symbol.iterator]: function* () {},
} as unknown as DOMRectList;

if (typeof Range !== 'undefined') {
  if (typeof Range.prototype.getBoundingClientRect !== 'function') {
    Range.prototype.getBoundingClientRect = () => zeroRect;
  }
  if (typeof Range.prototype.getClientRects !== 'function') {
    Range.prototype.getClientRects = () => emptyRects;
  }
}

// jsdom does not implement matchMedia (Semi grid Row / responsive hooks need it).
if (typeof window !== 'undefined' && typeof window.matchMedia !== 'function') {
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    writable: true,
    value: (query: string): MediaQueryList =>
      ({
        matches: false,
        media: query,
        onchange: null,
        addListener: () => {},
        removeListener: () => {},
        addEventListener: () => {},
        removeEventListener: () => {},
        dispatchEvent: () => false,
      }) as MediaQueryList,
  });
}

// jsdom does not implement ResizeObserver (Semi layout/resize hooks need it).
if (typeof globalThis.ResizeObserver !== 'function') {
  class ResizeObserverStub implements ResizeObserver {
    observe(): void {}
    unobserve(): void {}
    disconnect(): void {}
  }
  Object.defineProperty(globalThis, 'ResizeObserver', {
    value: ResizeObserverStub,
    configurable: true,
    writable: true,
  });
}

beforeAll(async () => {
  // Semi Tooltip 的 100ms 定位兜底定时器没有保存 timer id，卸载时无法 clear；
  // jsdom 没有真实布局会稳定走到这个兜底。动态 import 放在 canvas stub 安装之后，
  // 避免 Semi 依赖的 lottie 在 stub 前初始化。卸载前让后续兜底 emit 变成 no-op，
  // 模拟生产浏览器中“组件销毁后不再定位”的正确语义，不把异步异常吞掉。
  const { default: Tooltip } = await import('@douyinfe/semi-ui/lib/es/tooltip');
  const tooltipPrototype = Tooltip.prototype as typeof Tooltip.prototype & {
    cachedLatestTransitionState?: string;
  };
  const originalTooltipUnmount = tooltipPrototype.componentWillUnmount;
  tooltipPrototype.componentWillUnmount = function componentWillUnmount() {
    this.cachedLatestTransitionState = 'leave';
    originalTooltipUnmount.call(this);
  };
  server.listen({ onUnhandledRequest: 'error' });
});

afterEach(async () => {
  // Semi 浮层在 jsdom 无布局时最多等 100ms 安全定时器才完成插入定位；
  // 先耗尽该定时器再卸载，避免卸载后回调读到空 trigger 而产生间歇 unhandled error。
  vi.useRealTimers();
  if (document.querySelector('.semi-portal-inner') !== null) {
    await new Promise((resolve) => setTimeout(resolve, 120));
  }
  cleanup();
  server.resetHandlers();
});

afterAll(() => {
  server.close();
});
