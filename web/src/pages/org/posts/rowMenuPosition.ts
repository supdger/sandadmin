export type RowMenuPosition = 'topRight' | 'bottomRight';

export interface MenuPositionInput {
  rowIndex: number;
  rowCount: number;
  itemCount: number;
  rowHeight?: number;
}

// Semi 菜单项为 20px 行高加上下各 8px 内边距，菜单本身上下内边距合计 8px。
const MENU_ITEM_HEIGHT = 36;
const MENU_VERTICAL_PADDING = 8;
// 岗位表 default 行：24px 小按钮加上下各 16px 单元格内边距，再加 1px 行边框。
const DEFAULT_ROW_HEIGHT = 57;

export function rowMenuHeight(itemCount: number): number {
  return itemCount > 0 ? itemCount * MENU_ITEM_HEIGHT + MENU_VERTICAL_PADDING : 0;
}

/**
 * 菜单向下展开时不能伸进表格底栏。行高换算按整行保守取整：
 * 当前行下方不足菜单所占行数时，本行统一向上弹出。
 */
export function resolveRowMenuPosition({
  rowIndex,
  rowCount,
  itemCount,
  rowHeight = DEFAULT_ROW_HEIGHT,
}: MenuPositionInput): RowMenuPosition {
  if (rowCount <= 0 || itemCount <= 0) {
    return 'bottomRight';
  }
  const rowsBelow = Math.max(0, rowCount - rowIndex - 1);
  const menuRowSpan = Math.ceil(rowMenuHeight(itemCount) / rowHeight);
  return rowsBelow < menuRowSpan ? 'topRight' : 'bottomRight';
}
