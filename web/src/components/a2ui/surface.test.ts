import { describe, expect, it } from 'vitest';

import { applyA2uiMessage, readJsonPointer, writeJsonPointer } from './surface';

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

describe('applyA2uiMessage', () => {
  it('畸形 components 不进入 surface 状态，后续正常消息仍可应用', () => {
    const created = applyA2uiMessage({}, {
      createSurface: {
        surfaceId: 'card_1',
        components: [{ id: 'root', component: 'Column', children: ['text'] }],
      },
    });
    const rejected = applyA2uiMessage(created, {
      updateComponents: { surfaceId: 'card_1', components: [{ id: 'text', children: [] }] },
    });

    expect(rejected).toBe(created);
    expect(rejected.card_1.components.text).toBeUndefined();

    const accepted = applyA2uiMessage(created, {
      updateComponents: { surfaceId: 'card_1', components: [{ id: 'text', component: 'Text', text: '正常内容' }] },
    });

    expect(accepted.card_1.components.text?.component).toBe('Text');
  });

  it('畸形 createSurface 不会创建 surface', () => {
    const next = applyA2uiMessage({}, {
      createSurface: { surfaceId: 'card_1', components: { root: { id: 'root', component: 'Column' } } },
    });

    expect(next).toEqual({});
  });
});
