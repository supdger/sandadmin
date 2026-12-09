import { A2UI_CATALOG_ID, type A2uiComponent, type A2uiEnvelope, type JsonObject, type JsonValue } from './types';

// 单张卡片的渲染资源上限。展开数把共享子树的重复展开也算进去，DAG 不能靠复用节点绕过限制。
export const A2UI_DEPTH_LIMIT = 24;
export const A2UI_EXPANSION_LIMIT = 200;

const JSON_DEPTH_LIMIT = 64;
const MESSAGE_KEYS = ['createSurface', 'updateComponents', 'updateDataModel', 'deleteSurface'] as const;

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

function isPrototypeKey(key: string): boolean {
  return key === '__proto__' || key === 'constructor' || key === 'prototype';
}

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
    isPrototypeKey(key)
  );
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function isJsonValue(value: unknown, depth = 0): value is JsonValue {
  if (depth > JSON_DEPTH_LIMIT) {
    return false;
  }
  if (value === null || typeof value === 'string' || typeof value === 'boolean') {
    return true;
  }
  if (typeof value === 'number') {
    return Number.isFinite(value);
  }
  if (Array.isArray(value)) {
    return value.every((item) => isJsonValue(item, depth + 1));
  }
  if (isRecord(value)) {
    return Object.values(value).every((item) => isJsonValue(item, depth + 1));
  }
  return false;
}

function isJsonObject(value: unknown): value is JsonObject {
  return isRecord(value) && isJsonValue(value);
}

function isA2uiComponent(value: unknown): value is A2uiComponent {
  if (!isRecord(value) || typeof value.id !== 'string' || value.id === '' || isPrototypeKey(value.id)) {
    return false;
  }
  if (typeof value.component !== 'string' || value.component === '') {
    return false;
  }
  if (!Object.values(value).every((item) => isJsonValue(item))) {
    return false;
  }
  if ('child' in value && typeof value.child !== 'string') {
    return false;
  }
  if ('children' in value && (!Array.isArray(value.children) || !value.children.every((item) => typeof item === 'string'))) {
    return false;
  }
  return true;
}

function isA2uiComponentList(value: unknown): value is A2uiComponent[] {
  if (!Array.isArray(value)) {
    return false;
  }
  const ids = new Set<string>();
  for (const item of value) {
    if (!isA2uiComponent(item) || ids.has(item.id)) {
      return false;
    }
    ids.add(item.id);
  }
  return true;
}

function hasOnlyJsonValues(value: Record<string, unknown>): boolean {
  return Object.values(value).every((item) => isJsonValue(item));
}

function validCreateSurface(value: unknown): boolean {
  if (!isRecord(value) || typeof value.surfaceId !== 'string' || value.surfaceId === '' || !hasOnlyJsonValues(value)) {
    return false;
  }
  if ('catalogId' in value && typeof value.catalogId !== 'string') return false;
  if ('sendDataModel' in value && typeof value.sendDataModel !== 'boolean') return false;
  if ('components' in value && !isA2uiComponentList(value.components)) return false;
  if ('dataModel' in value && !isJsonObject(value.dataModel)) return false;
  return true;
}

function validUpdateComponents(value: unknown): boolean {
  return (
    isRecord(value) &&
    typeof value.surfaceId === 'string' &&
    value.surfaceId !== '' &&
    hasOnlyJsonValues(value) &&
    isA2uiComponentList(value.components)
  );
}

function validUpdateModel(value: unknown): boolean {
  return (
    isRecord(value) &&
    typeof value.surfaceId === 'string' &&
    value.surfaceId !== '' &&
    hasOnlyJsonValues(value) &&
    (!('path' in value) || typeof value.path === 'string') &&
    Object.prototype.hasOwnProperty.call(value, 'value')
  );
}

function validDeleteSurface(value: unknown): boolean {
  return isRecord(value) && typeof value.surfaceId === 'string' && value.surfaceId !== '' && hasOnlyJsonValues(value);
}

/** 流消息进入 surface 状态前的结构边界；语义白名单仍在渲染侧按卡片拦截。 */
export function isA2uiEnvelope(value: unknown): value is A2uiEnvelope {
  if (!isRecord(value)) {
    return false;
  }
  if ('version' in value && typeof value.version !== 'string') {
    return false;
  }
  const count = MESSAGE_KEYS.filter((key) => key in value).length;
  if (count !== 1) {
    return false;
  }
  if ('createSurface' in value) return validCreateSurface(value.createSurface);
  if ('updateComponents' in value) return validUpdateComponents(value.updateComponents);
  if ('updateDataModel' in value) return validUpdateModel(value.updateDataModel);
  return validDeleteSurface(value.deleteSurface);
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
