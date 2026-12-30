import { describe, expect, it } from 'vitest';

import { toDayEndIso, toDayStartIso } from './dateOnly';

describe('log date range helpers', () => {
  it('converts the picked day to local start and end instants', () => {
    const start = new Date(toDayStartIso('2026-06-09') ?? '');
    const end = new Date(toDayEndIso('2026-06-09') ?? '');

    expect(start.getFullYear()).toBe(2026);
    expect(start.getMonth()).toBe(5);
    expect(start.getDate()).toBe(9);
    expect(start.getHours()).toBe(0);
    expect(start.getMinutes()).toBe(0);
    expect(end.getHours()).toBe(23);
    expect(end.getMinutes()).toBe(59);
    expect(end.getSeconds()).toBe(59);
  });

  it('keeps empty picker values empty', () => {
    expect(toDayStartIso(undefined)).toBeUndefined();
    expect(toDayEndIso('')).toBeUndefined();
  });
});
