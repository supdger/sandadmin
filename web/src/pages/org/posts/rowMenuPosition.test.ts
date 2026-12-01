import { describe, expect, it } from 'vitest';

import { resolveRowMenuPosition, rowMenuHeight } from './rowMenuPosition';

describe('resolveRowMenuPosition', () => {
  it('两个菜单项时倒数第一和倒数第二行都向上弹出', () => {
    expect(resolveRowMenuPosition({ rowIndex: 5, rowCount: 6, itemCount: 2 })).toBe('topRight');
    expect(resolveRowMenuPosition({ rowIndex: 4, rowCount: 6, itemCount: 2 })).toBe('topRight');
    expect(resolveRowMenuPosition({ rowIndex: 3, rowCount: 6, itemCount: 2 })).toBe('bottomRight');
  });

  it('菜单高度按实际项数计算，单项菜单倒数第二行仍向下弹出', () => {
    expect(rowMenuHeight(1)).toBe(44);
    expect(rowMenuHeight(2)).toBe(80);
    expect(resolveRowMenuPosition({ rowIndex: 4, rowCount: 6, itemCount: 1 })).toBe('bottomRight');
    expect(resolveRowMenuPosition({ rowIndex: 5, rowCount: 6, itemCount: 1 })).toBe('topRight');
  });

  it('行高变化时按换算后的所占行数判断', () => {
    expect(resolveRowMenuPosition({ rowIndex: 3, rowCount: 6, itemCount: 2, rowHeight: 30 })).toBe('topRight');
    expect(resolveRowMenuPosition({ rowIndex: 2, rowCount: 6, itemCount: 2, rowHeight: 30 })).toBe('bottomRight');
  });
});
