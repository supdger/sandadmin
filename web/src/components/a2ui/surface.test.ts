import { describe, expect, it } from 'vitest';

import { readJsonPointer, writeJsonPointer } from './surface';

describe('writeJsonPointer', () => {
  it('按路径写入、删除并保留原对象不变', () => {
    const model = { user: { name: '旧名字' } };
    const next = writeJsonPointer(model, '/user/name', '新名字');

    expect(next).toEqual({ user: { name: '新名字' } });
    expect(model).toEqual({ user: { name: '旧名字' } });
    expect(writeJsonPointer(next, '/user/name', null)).toEqual({ user: {} });
    expect(readJsonPointer(next, '/user/name')).toBe('新名字');
  });

  it('拒绝原型链路径，避免污染对象原型', () => {
    const model = { safe: true };
    const next = writeJsonPointer(model, '/__proto__/polluted', 'bad');

    expect(next).toBe(model);
    expect(({} as Record<string, unknown>).polluted).toBeUndefined();
  });
});
