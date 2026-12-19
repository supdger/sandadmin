import {
  A2UI_CATALOG_ID,
  type A2uiComponent,
  type A2uiComponentKind,
  type A2uiEnvelope,
  type JsonObject,
  type JsonValue,
} from './types';

const MAX_DEPTH = 8;
const MAX_COMPONENTS = 80;
const MAX_CHILDREN = 30;
const MAX_TEXT_LENGTH = 4000;

const COMPONENT_KEYS: Record<A2uiComponentKind, string[]> = {
  Card: ['id', 'component', 'child', 'weight'],
  Column: ['id', 'component', 'children', 'justify', 'align', 'weight'],
  Row: ['id', 'component', 'children', 'justify', 'align', 'weight'],
  List: ['id', 'component', 'children', 'direction', 'align', 'weight'],
  Text: ['id', 'component', 'text', 'variant', 'weight'],
  Divider: ['id', 'component', 'axis', 'weight'],
  Button: ['id', 'component', 'child', 'variant', 'action', 'weight'],
};

const MESSAGE_TYPES = ['createSurface', 'updateComponents', 'updateDataModel', 'deleteSurface'] as const;
const JUSTIFY_VALUES = ['start', 'center', 'end', 'spaceBetween', 'spaceAround', 'spaceEvenly', 'stretch'];
const ALIGN_VALUES = ['start', 'center', 'end', 'stretch'];
const BUTTON_VARIANTS = ['default', 'primary', 'borderless'];
const TEXT_VARIANTS = ['caption', 'body'];

export type A2uiValidationResult =
  | { ok: true; envelope: A2uiEnvelope }
  | { ok: false; reason: string };

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value);
}

function fail(reason: string): A2uiValidationResult {
  return { ok: false, reason };
}

function validIdentifier(value: unknown): value is string {
  return (
    typeof value === 'string' &&
    /^[a-zA-Z_][a-zA-Z0-9_.:-]{0,63}$/.test(value) &&
    !['__proto__', 'prototype', 'constructor'].includes(value)
  );
}

function validModelPath(value: unknown): value is string {
  if (typeof value !== 'string' || !/^\/[a-zA-Z0-9_/-]{0,200}$/.test(value) || value.includes('//')) {
    return false;
  }
  return value
    .split('/')
    .filter(Boolean)
    .every((segment) => !['__proto__', 'prototype', 'constructor'].includes(segment));
}

function hasDangerousProtocol(value: string): boolean {
  return /(?:javascript|vbscript|data)\s*:/i.test(value);
}

function cleanText(value: unknown): string | null {
  if (typeof value !== 'string' || value.length > MAX_TEXT_LENGTH) {
    return null;
  }
  const withoutTags = value.replace(/<[^>]*>/g, '');
  const withoutControls = [...withoutTags]
    .filter((char) => {
      const code = char.charCodeAt(0);
      return !(code <= 8 || code === 11 || code === 12 || (code >= 14 && code <= 31) || code === 127);
    })
    .join('');
  return hasDangerousProtocol(withoutControls) ? null : withoutControls;
}

function cleanScalarTree(value: unknown, depth: number): JsonValue | undefined {
  if (depth > MAX_DEPTH) {
    return undefined;
  }
  if (value === null || typeof value === 'boolean') {
    return value;
  }
  if (typeof value === 'number') {
    return Number.isFinite(value) ? value : undefined;
  }
  if (typeof value === 'string') {
    return cleanText(value) ?? undefined;
  }
  if (Array.isArray(value)) {
    const items: JsonValue[] = [];
    for (const item of value) {
      const clean = cleanScalarTree(item, depth + 1);
      if (clean === undefined) {
        return undefined;
      }
      items.push(clean);
    }
    return items;
  }
  if (isRecord(value)) {
    const object: JsonObject = {};
    for (const [key, item] of Object.entries(value)) {
      if (['__proto__', 'prototype', 'constructor'].includes(key)) {
        return undefined;
      }
      const clean = cleanScalarTree(item, depth + 1);
      if (clean === undefined) {
        return undefined;
      }
      object[key] = clean;
    }
    return object;
  }
  return undefined;
}

function onlyKeys(value: Record<string, unknown>, allowed: string[]): boolean {
  return Object.keys(value).every((key) => allowed.includes(key));
}

function cleanEnum(
  component: Record<string, unknown>,
  clean: A2uiComponent,
  key: 'variant' | 'justify' | 'align' | 'direction' | 'axis',
  allowed: string[],
): boolean {
  if (!(key in component)) {
    return true;
  }
  const value = component[key];
  if (typeof value !== 'string' || !allowed.includes(value)) {
    return false;
  }
  if (key === 'direction' || key === 'axis') {
    clean[key] = value as never;
  } else {
    clean[key] = value;
  }
  return true;
}

function cleanAction(value: unknown): A2uiComponent['action'] | null {
  if (!isRecord(value) || Object.keys(value).join(',') !== 'event' || !isRecord(value.event)) {
    return null;
  }
  if (!onlyKeys(value.event, ['name', 'userMessage', 'context']) || !validIdentifier(value.event.name)) {
    return null;
  }
  const event: NonNullable<A2uiComponent['action']>['event'] = { name: value.event.name };
  if ('userMessage' in value.event) {
    const userMessage = cleanText(value.event.userMessage);
    if (userMessage === null || userMessage.length > 1000) {
      return null;
    }
    event.userMessage = userMessage;
  }
  if ('context' in value.event) {
    if (!isRecord(value.event.context)) {
      return null;
    }
    const context = cleanScalarTree(value.event.context, 1);
    if (context === undefined || Array.isArray(context) || context === null || typeof context !== 'object') {
      return null;
    }
    event.context = context;
  }
  return { event };
}

function cleanComponent(value: unknown): A2uiComponent | null {
  if (!isRecord(value) || typeof value.component !== 'string' || !Object.prototype.hasOwnProperty.call(COMPONENT_KEYS, value.component)) {
    return null;
  }
  const kind = value.component as A2uiComponentKind;
  if (!onlyKeys(value, COMPONENT_KEYS[kind]) || !validIdentifier(value.id)) {
    return null;
  }
  const clean: A2uiComponent = { id: value.id, component: kind };
  if ('weight' in value) {
    if (typeof value.weight !== 'number' || !Number.isFinite(value.weight)) {
      return null;
    }
    clean.weight = value.weight;
  }
  if (kind === 'Text' && !cleanEnum(value, clean, 'variant', TEXT_VARIANTS)) {
    return null;
  }
  if (kind === 'Button' && !cleanEnum(value, clean, 'variant', BUTTON_VARIANTS)) {
    return null;
  }
  if (!cleanEnum(value, clean, 'justify', JUSTIFY_VALUES) || !cleanEnum(value, clean, 'align', ALIGN_VALUES)) {
    return null;
  }
  if (!cleanEnum(value, clean, 'direction', ['vertical', 'horizontal']) || !cleanEnum(value, clean, 'axis', ['horizontal', 'vertical'])) {
    return null;
  }
  if ('text' in value) {
    const text = cleanText(value.text);
    if (text === null) {
      return null;
    }
    clean.text = text;
  }
  if ('child' in value) {
    if (!validIdentifier(value.child)) {
      return null;
    }
    clean.child = value.child;
  }
  if ('children' in value) {
    if (Array.isArray(value.children)) {
      if (value.children.length > MAX_CHILDREN || !value.children.every(validIdentifier)) {
        return null;
      }
      clean.children = [...value.children];
    } else if (isRecord(value.children)) {
      if (
        !onlyKeys(value.children, ['componentId', 'path']) ||
        !validIdentifier(value.children.componentId) ||
        !validModelPath(value.children.path)
      ) {
        return null;
      }
      clean.children = { componentId: value.children.componentId, path: value.children.path };
    } else {
      return null;
    }
  }
  if ('action' in value) {
    const action = cleanAction(value.action);
    if (!action) {
      return null;
    }
    clean.action = action;
  }
  const required: Partial<Record<A2uiComponentKind, string[]>> = {
    Card: ['child'],
    Column: ['children'],
    Row: ['children'],
    List: ['children'],
    Text: ['text'],
    Button: ['child', 'action'],
  };
  if ((required[kind] ?? []).some((key) => !(key in clean))) {
    return null;
  }
  return clean;
}

function componentReferences(component: A2uiComponent): string[] {
  const references: string[] = [];
  if (component.child) {
    references.push(component.child);
  }
  if (Array.isArray(component.children)) {
    references.push(...component.children);
  } else if (component.children) {
    references.push(component.children.componentId);
  }
  return references;
}

function validGraph(components: A2uiComponent[]): boolean {
  const referencesById = new Map<string, string[]>();
  for (const component of components) {
    referencesById.set(component.id, componentReferences(component));
  }
  const states = new Map<string, 'visiting' | 'done'>();
  const walk = (id: string, depth: number): boolean => {
    if (depth > MAX_DEPTH || states.get(id) === 'visiting') {
      return false;
    }
    if (states.get(id) === 'done') {
      return true;
    }
    states.set(id, 'visiting');
    for (const reference of referencesById.get(id) ?? []) {
      if (referencesById.has(reference) && !walk(reference, depth + 1)) {
        return false;
      }
    }
    states.set(id, 'done');
    return true;
  };
  return components.every((component) => walk(component.id, 1));
}

function cleanComponents(value: unknown, requireInternalReferences: boolean): A2uiComponent[] | null {
  if (!Array.isArray(value) || value.length === 0 || value.length > MAX_COMPONENTS) {
    return null;
  }
  const clean: A2uiComponent[] = [];
  const ids = new Set<string>();
  for (const item of value) {
    const component = cleanComponent(item);
    if (!component || ids.has(component.id)) {
      return null;
    }
    ids.add(component.id);
    clean.push(component);
  }
  if (!validGraph(clean)) {
    return null;
  }
  if (requireInternalReferences) {
    for (const component of clean) {
      if (componentReferences(component).some((reference) => !ids.has(reference))) {
        return null;
      }
    }
  }
  return clean;
}

/** 严格校验 A2UI v1.0 信封；任何未知组件、未知字段、危险文本或超深结构都整体拒绝。 */
export function validateA2uiEnvelope(input: unknown): A2uiValidationResult {
  if (!isRecord(input) || input.version !== '1.0') {
    return fail('invalid_envelope');
  }
  const types = Object.keys(input).filter((key) => key !== 'version');
  if (types.length !== 1 || !MESSAGE_TYPES.includes(types[0] as (typeof MESSAGE_TYPES)[number])) {
    return fail('invalid_envelope');
  }
  const type = types[0] as (typeof MESSAGE_TYPES)[number];
  const payload = input[type];
  if (!isRecord(payload)) {
    return fail('invalid_payload');
  }
  if (!validIdentifier(payload.surfaceId)) {
    return fail('invalid_surface');
  }

  if (type === 'createSurface') {
    if (!onlyKeys(payload, ['surfaceId', 'catalogId', 'sendDataModel', 'components', 'dataModel'])) {
      return fail('unknown_field');
    }
    if ('catalogId' in payload && payload.catalogId !== A2UI_CATALOG_ID) {
      return fail('invalid_catalog');
    }
    if ('sendDataModel' in payload && typeof payload.sendDataModel !== 'boolean') {
      return fail('invalid_data_model_flag');
    }
    const envelope: A2uiEnvelope = {
      version: '1.0',
      createSurface: {
        surfaceId: payload.surfaceId,
        ...(typeof payload.catalogId === 'string' ? { catalogId: payload.catalogId } : {}),
        ...(typeof payload.sendDataModel === 'boolean' ? { sendDataModel: payload.sendDataModel } : {}),
      },
    };
    if ('components' in payload) {
      const components = cleanComponents(payload.components, true);
      if (!components) {
        return fail('invalid_components');
      }
      envelope.createSurface!.components = components;
    }
    if ('dataModel' in payload) {
      if (!isRecord(payload.dataModel)) {
        return fail('invalid_data_model');
      }
      const cleanModel = cleanScalarTree(payload.dataModel, 1);
      if (cleanModel === undefined || Array.isArray(cleanModel) || cleanModel === null || typeof cleanModel !== 'object') {
        return fail('invalid_data_model');
      }
      envelope.createSurface!.dataModel = cleanModel;
    }
    return { ok: true, envelope };
  }

  if (type === 'updateComponents') {
    if (!onlyKeys(payload, ['surfaceId', 'components'])) {
      return fail('unknown_field');
    }
    const components = cleanComponents(payload.components, false);
    if (!components) {
      return fail('invalid_components');
    }
    return { ok: true, envelope: { version: '1.0', updateComponents: { surfaceId: payload.surfaceId, components } } };
  }

  if (type === 'updateDataModel') {
    if (!onlyKeys(payload, ['surfaceId', 'path', 'value']) || !('value' in payload)) {
      return fail('unknown_field');
    }
    if ('path' in payload && !validModelPath(payload.path)) {
      return fail('invalid_path');
    }
    const value = cleanScalarTree(payload.value, 1);
    if (value === undefined) {
      return fail('invalid_value');
    }
    return {
      ok: true,
      envelope: {
        version: '1.0',
        updateDataModel: {
          surfaceId: payload.surfaceId,
          ...(typeof payload.path === 'string' ? { path: payload.path } : {}),
          value,
        },
      },
    };
  }

  if (!onlyKeys(payload, ['surfaceId'])) {
    return fail('unknown_field');
  }
  return { ok: true, envelope: { version: '1.0', deleteSurface: { surfaceId: payload.surfaceId } } };
}
