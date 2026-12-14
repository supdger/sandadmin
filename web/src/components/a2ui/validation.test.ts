import { describe, expect, it } from 'vitest';

import { A2UI_CATALOG_ID, type A2uiComponent } from './types';
import { isAllowedComponentName, validateA2uiComponent } from './validation';

function componentOf(name: string, extra: Record<string, unknown> = {}): A2uiComponent {
  return { id: 'root', component: name, text: '正常内容', ...extra };
}

describe('validateA2uiComponent', () => {
  it.each(['toString', 'constructor', '__proto__', 'prototype', 'Surface', 'Iframe'])(
    '安全拒绝异常或原型链组件名 %s',
    (name) => {
      let errors: string[] = [];
      expect(() => {
        errors = validateA2uiComponent(componentOf(name), A2UI_CATALOG_ID);
      }).not.toThrow();

      expect(isAllowedComponentName(name)).toBe(false);
      expect(errors.some((message) => message.includes('不允许渲染'))).toBe(true);
    },
  );

  it.each(['javascript:alert(1)', 'data:text/html,<script>alert(1)</script>', 'vbscript:msgbox(1)'])(
    '拦截危险协议地址 %s',
    (url) => {
      const errors = validateA2uiComponent(
        componentOf('Text', { '@metadata': { target: { href: `  ${url}` } } }),
        A2UI_CATALOG_ID,
      );

      expect(errors).toContain('拦截不安全地址 @metadata');
    },
  );

  it('允许白名单组件和普通 https 地址', () => {
    const errors = validateA2uiComponent(
      componentOf('Text', { '@metadata': { target: { href: 'https://example.com/docs' } } }),
      A2UI_CATALOG_ID,
    );

    expect(errors).toEqual([]);
    expect(isAllowedComponentName('Text')).toBe(true);
  });
});
