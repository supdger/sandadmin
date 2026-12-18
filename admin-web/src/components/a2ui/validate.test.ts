import { describe, expect, it } from 'vitest';

import { A2UI_CATALOG_ID } from './types';
import { validateA2uiEnvelope } from './validate';

function validCard() {
  return {
    version: '1.0',
    createSurface: {
      surfaceId: 'surface_1',
      catalogId: A2UI_CATALOG_ID,
      sendDataModel: true,
      dataModel: { query: { tool: 'search' } },
      components: [
        { id: 'root', component: 'Card', child: 'body' },
        { id: 'body', component: 'Column', children: ['title', 'refresh'] },
        { id: 'title', component: 'Text', text: '查询结果' },
        {
          id: 'refresh',
          component: 'Button',
          child: 'refresh_label',
          variant: 'primary',
          action: { event: { name: 'refresh', context: { tool: 'search' } } },
        },
        { id: 'refresh_label', component: 'Text', text: '刷新' },
      ],
    },
  };
}

describe('validateA2uiEnvelope', () => {
  it('放行 v1.0 白名单卡片并保留 Button 动作', () => {
    const result = validateA2uiEnvelope(validCard());
    expect(result.ok).toBe(true);
    if (result.ok) {
      expect(result.envelope.createSurface?.components).toHaveLength(5);
      const button = result.envelope.createSurface?.components?.find((item) => item.id === 'refresh');
      expect(button?.action?.event.name).toBe('refresh');
    }
  });

  it('拒绝未知组件', () => {
    const input = validCard();
    input.createSurface.components[2] = { id: 'title', component: 'Script', text: 'alert(1)' } as never;
    expect(validateA2uiEnvelope(input).ok).toBe(false);
  });

  it('继承来的对象属性不会被当成合法组件', () => {
    const input = validCard();
    input.createSurface.components[2] = { id: 'title', component: 'constructor', text: 'alert(1)' } as never;
    expect(() => validateA2uiEnvelope(input)).not.toThrow();
    expect(validateA2uiEnvelope(input).ok).toBe(false);
  });

  it('拒绝未知字段和错误 catalog', () => {
    const unknownField = validCard() as unknown as Record<string, unknown>;
    (unknownField.createSurface as Record<string, unknown>).extra = true;
    expect(validateA2uiEnvelope(unknownField).ok).toBe(false);

    const wrongCatalog = validCard();
    wrongCatalog.createSurface.catalogId = 'https://evil.example/catalog.json';
    expect(validateA2uiEnvelope(wrongCatalog).ok).toBe(false);
  });

  it('拒绝 javascript、vbscript 和 data 协议文本', () => {
    for (const text of ['javascript:alert(1)', ' vbscript:evil', 'data:text/html,x']) {
      const input = validCard();
      input.createSurface.components[2].text = text;
      expect(validateA2uiEnvelope(input).ok).toBe(false);
    }
  });

  it('拒绝组件循环引用', () => {
    const input = validCard();
    input.createSurface.components = [
      { id: 'a', component: 'Card', child: 'b' },
      { id: 'b', component: 'Column', children: ['a'] },
    ];
    expect(validateA2uiEnvelope(input).ok).toBe(false);
  });

  it('拒绝超过八层的组件嵌套', () => {
    const components: Record<string, unknown>[] = [{ id: 'root', component: 'Card', child: 'c1' }];
    for (let index = 1; index <= 9; index += 1) {
      components.push({ id: `c${index}`, component: 'Column', children: index === 9 ? ['end'] : [`c${index + 1}`] });
    }
    components.push({ id: 'end', component: 'Text', text: '太深了' });
    const input = validCard();
    input.createSurface.components = components as never;
    expect(validateA2uiEnvelope(input).ok).toBe(false);
  });

  it('拒绝不完整 Button 和非法动作上下文', () => {
    const missingAction = validCard();
    missingAction.createSurface.components[3] = { id: 'refresh', component: 'Button', child: 'refresh_label' } as never;
    expect(validateA2uiEnvelope(missingAction).ok).toBe(false);

    const badContext = validCard();
    const button = badContext.createSurface.components[3] as unknown as Record<string, unknown>;
    const action = button.action as Record<string, unknown>;
    const event = action.event as Record<string, unknown>;
    event.context = { safe: 'javascript:alert(1)' };
    expect(validateA2uiEnvelope(badContext).ok).toBe(false);
  });

  it('拒绝非法数据路径和原型污染键', () => {
    const input = {
      version: '1.0',
      updateDataModel: { surfaceId: 'surface_1', path: '/__proto__/x', value: 'x' },
    };
    expect(validateA2uiEnvelope(input).ok).toBe(false);
  });
});
