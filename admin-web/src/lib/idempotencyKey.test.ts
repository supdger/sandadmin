import { afterEach, describe, expect, it, vi } from 'vitest';

import { createIdempotencyKey } from './idempotencyKey';

describe('createIdempotencyKey', () => {
  afterEach(() => {
    vi.unstubAllGlobals();
  });

  it('优先使用浏览器随机 UUID', () => {
    vi.stubGlobal('crypto', {
      randomUUID: () => '11111111-2222-4333-8444-555555555555',
    });

    expect(createIdempotencyKey()).toBe('11111111-2222-4333-8444-555555555555');
  });

  it('HTTP 内网没有 randomUUID 时仍生成合法 UUID 形状', () => {
    vi.stubGlobal('crypto', {
      getRandomValues: (bytes: Uint8Array) => bytes.fill(1),
    });

    const key = createIdempotencyKey();
    expect(key).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
  });
});
