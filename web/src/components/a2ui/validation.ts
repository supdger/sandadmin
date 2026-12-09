import { A2UI_CATALOG_ID, type A2uiComponent } from './types';

// 危险 HTML 键名只许拦截；渲染侧依赖 React escapeHtml 语义，不二次拼接 HTML。

const COMMON_PROPS = new Set(['id', 'component', '@catalogId', '@accessibility', '@metadata', '@checks']);

const COMPONENT_PROPS: Record<string, Set<string>> = {
  Card: new Set(['child', 'children', 'title']),
  Column: new Set(['children', 'align', 'justify', 'weight']),
  Row: new Set(['children', 'align', 'justify', 'weight']),
  Text: new Set(['text', 'variant']),
  Divider: new Set([]),
  Table: new Set(['columns', 'rows', 'rowKey', 'emptyText']),
  Form: new Set(['children']),
  TextField: new Set(['label', 'value', 'placeholder', 'disabled', 'variant']),
  TextArea: new Set(['label', 'value', 'placeholder', 'disabled', 'rows']),
  Checkbox: new Set(['label', 'checked', 'disabled']),
  Select: new Set(['label', 'value', 'options', 'placeholder', 'disabled']),
  Button: new Set(['child', 'text', 'action', 'variant', 'disabled']),
};

const IDENTIFIER = /^[\p{L}\p{Nl}_][\p{L}\p{Nl}\p{Nd}\p{Mn}\p{Mc}\p{Pc}]*$/u;

function isDangerousKey(key: string): boolean {
  const lower = key.toLowerCase();
  return (
    lower === 'dangerouslysetinnerhtml' ||
    lower === 'innerhtml' ||
    lower === 'outerhtml' ||
    lower === 'html' ||
    lower === 'script' ||
    lower === 'srcdoc' ||
    lower === 'formaction' ||
    lower.startsWith('on') ||
    key === '__proto__' ||
    key === 'constructor' ||
    key === 'prototype'
  );
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function hasUnsafeUrl(value: unknown, depth = 0): boolean {
  if (depth > 8) {
    return true;
  }
  if (typeof value === 'string') {
    return /^\s*(javascript|data|vbscript):/i.test(value);
  }
  if (Array.isArray(value)) {
    return value.some((item) => hasUnsafeUrl(item, depth + 1));
  }
  if (isRecord(value)) {
    return Object.entries(value).some(
      ([key, item]) => (key.toLowerCase() === 'url' || key.toLowerCase() === 'href') && hasUnsafeUrl(item, depth + 1),
    );
  }
  return false;
}

export function validateA2uiComponent(component: A2uiComponent, surfaceCatalogId?: string): string[] {
  const errors: string[] = [];
  if (!IDENTIFIER.test(component.id)) {
    errors.push('组件标识不合法');
  }
  if (!(component.component in COMPONENT_PROPS) || component.component === 'Surface') {
    errors.push(`不允许渲染 ${component.component || '未知'} 组件`);
  }
  const catalogId = typeof component['@catalogId'] === 'string' ? component['@catalogId'] : surfaceCatalogId;
  if (catalogId !== A2UI_CATALOG_ID) {
    errors.push('组件目录不在白名单内');
  }
  const allowed = COMPONENT_PROPS[component.component];
  for (const key of Object.keys(component)) {
    if (isDangerousKey(key)) {
      errors.push(`拦截危险属性 ${key}`);
      continue;
    }
    if (!COMMON_PROPS.has(key) && allowed && !allowed.has(key)) {
      errors.push(`不允许属性 ${key}`);
      continue;
    }
    if (hasUnsafeUrl(component[key])) {
      errors.push(`拦截不安全地址 ${key}`);
    }
  }
  return errors;
}

export function isAllowedComponentName(name: string): boolean {
  return name in COMPONENT_PROPS;
}

/** Table 行键契约：每行在 rowKey 字段上必须有唯一的非空字符串或数字，缺失或重复会让行状态错乱。 */
export function validateTableRowKeys(rows: Record<string, unknown>[], rowKey: string): string[] {
  const errors: string[] = [];
  const seen = new Set<string | number>();
  rows.forEach((row, index) => {
    const value = row[rowKey];
    if ((typeof value === 'string' && value !== '') || typeof value === 'number') {
      if (seen.has(value)) {
        errors.push(`第 ${index + 1} 行行键 ${rowKey} 重复`);
      } else {
        seen.add(value);
      }
      return;
    }
    errors.push(`第 ${index + 1} 行缺少行键 ${rowKey}`);
  });
  return errors;
}
