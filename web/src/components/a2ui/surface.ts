import type { A2uiComponent, A2uiSurface, JsonObject, JsonValue } from './types';
import { isA2uiEnvelope } from './validation';

export type A2uiSurfaceMap = Record<string, A2uiSurface>;

function cloneJsonObject(value: JsonObject): JsonObject {
  return JSON.parse(JSON.stringify(value)) as JsonObject;
}

function pointerParts(path: string): string[] {
  if (path === '' || path === '/') {
    return [];
  }
  if (!path.startsWith('/')) {
    return [];
  }
  return path
    .slice(1)
    .split('/')
    .map((part) => part.replace(/~1/g, '/').replace(/~0/g, '~'));
}

export function readJsonPointer(model: JsonObject, path: string): JsonValue | undefined {
  let current: JsonValue | undefined = model;
  for (const part of pointerParts(path)) {
    if (Array.isArray(current)) {
      const index = Number(part);
      current = Number.isInteger(index) ? current[index] : undefined;
    } else if (typeof current === 'object' && current !== null) {
      current = (current as JsonObject)[part];
    } else {
      return undefined;
    }
  }
  return current;
}

/** upsert 语义：路径不存在则创建；value=null 时删除该键。 */
export function writeJsonPointer(model: JsonObject, path: string, value: JsonValue): JsonObject {
  const parts = pointerParts(path);
  if (parts.some((part) => part === '__proto__' || part === 'constructor' || part === 'prototype')) {
    return model;
  }
  if (parts.length === 0) {
    return typeof value === 'object' && value !== null && !Array.isArray(value)
      ? cloneJsonObject(value)
      : {};
  }
  const next = cloneJsonObject(model);
  let current: JsonObject = next;
  for (const part of parts.slice(0, -1)) {
    const child = current[part];
    if (typeof child !== 'object' || child === null || Array.isArray(child)) {
      current[part] = {};
    }
    current = current[part] as JsonObject;
  }
  const last = parts[parts.length - 1];
  if (value === null) {
    delete current[last];
  } else {
    current[last] = value;
  }
  return next;
}

function putComponents(
  target: Record<string, A2uiComponent>,
  components: A2uiComponent[] | undefined,
): Record<string, A2uiComponent> {
  const next = { ...target };
  for (const component of components ?? []) {
    if (component.id !== 'Surface') {
      next[component.id] = component;
    }
  }
  return next;
}

export function createSurface(input: {
  surfaceId: string;
  catalogId?: string;
  sendDataModel?: boolean;
  components?: A2uiComponent[];
  dataModel?: JsonObject;
}): A2uiSurface {
  return {
    surfaceId: input.surfaceId,
    catalogId: input.catalogId,
    sendDataModel: input.sendDataModel === true,
    components: putComponents({}, input.components),
    dataModel: input.dataModel ? cloneJsonObject(input.dataModel) : {},
  };
}

/** 按到达顺序应用 v1.0 信封；畸形信封、重复创建与未知表面更新会被忽略，防止流状态被破坏。 */
export function applyA2uiMessage(surfaces: A2uiSurfaceMap, message: unknown): A2uiSurfaceMap {
  if (!isA2uiEnvelope(message)) {
    return surfaces;
  }
  if (message.createSurface) {
    const input = message.createSurface;
    if (!input.surfaceId || surfaces[input.surfaceId]) {
      return surfaces;
    }
    return { ...surfaces, [input.surfaceId]: createSurface(input) };
  }
  if (message.updateComponents) {
    const input = message.updateComponents;
    const surface = surfaces[input.surfaceId];
    if (!surface) {
      return surfaces;
    }
    return {
      ...surfaces,
      [input.surfaceId]: { ...surface, components: putComponents(surface.components, input.components) },
    };
  }
  if (message.updateDataModel) {
    const input = message.updateDataModel;
    const surface = surfaces[input.surfaceId];
    if (!surface) {
      return surfaces;
    }
    return {
      ...surfaces,
      [input.surfaceId]: {
        ...surface,
        dataModel: writeJsonPointer(surface.dataModel, input.path ?? '/', input.value),
      },
    };
  }
  if (message.deleteSurface) {
    const input = message.deleteSurface;
    if (!surfaces[input.surfaceId]) {
      return surfaces;
    }
    const next = { ...surfaces };
    delete next[input.surfaceId];
    return next;
  }
  return surfaces;
}

export function updateSurfaceModel(
  surfaces: A2uiSurfaceMap,
  surfaceId: string,
  path: string,
  value: JsonValue,
): A2uiSurfaceMap {
  const surface = surfaces[surfaceId];
  if (!surface) {
    return surfaces;
  }
  return {
    ...surfaces,
    [surfaceId]: { ...surface, dataModel: writeJsonPointer(surface.dataModel, path, value) },
  };
}
