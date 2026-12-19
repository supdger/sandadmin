import type { A2uiEnvelope, A2uiSurface, A2uiSurfaceMap, JsonObject, JsonValue } from './types';

function copyModel(value: JsonObject): JsonObject {
  return { ...value };
}

function writeModelPath(model: JsonObject, path: string | undefined, value: JsonValue): JsonObject {
  if (!path || path === '/') {
    return typeof value === 'object' && value !== null && !Array.isArray(value) ? { ...value } : { value };
  }
  const segments = path.split('/').filter(Boolean);
  const root = copyModel(model);
  let cursor: JsonObject = root;
  for (const segment of segments.slice(0, -1)) {
    const existing = cursor[segment];
    const next = typeof existing === 'object' && existing !== null && !Array.isArray(existing) ? { ...existing } : {};
    cursor[segment] = next;
    cursor = next;
  }
  const last = segments[segments.length - 1];
  if (last) {
    cursor[last] = value;
  }
  return root;
}

/** 应用已通过白名单校验的 A2UI 消息；未通过校验的输入不得进入这里。 */
export function applyA2uiMessage(current: A2uiSurfaceMap, envelope: A2uiEnvelope): A2uiSurfaceMap {
  if (envelope.createSurface) {
    const payload = envelope.createSurface;
    const components = Object.fromEntries((payload.components ?? []).map((component) => [component.id, component]));
    const surface: A2uiSurface = {
      surfaceId: payload.surfaceId,
      catalogId: payload.catalogId,
      sendDataModel: payload.sendDataModel ?? false,
      components,
      rootId: payload.components?.find((component) => component.component === 'Card')?.id ?? payload.components?.[0]?.id ?? null,
      dataModel: payload.dataModel ?? {},
    };
    return { ...current, [payload.surfaceId]: surface };
  }

  if (envelope.updateComponents) {
    const payload = envelope.updateComponents;
    const surface = current[payload.surfaceId];
    if (!surface) {
      return current;
    }
    const components = { ...surface.components };
    for (const component of payload.components) {
      components[component.id] = component;
    }
    const rootId = surface.rootId && components[surface.rootId] ? surface.rootId : (payload.components[0]?.id ?? null);
    return { ...current, [payload.surfaceId]: { ...surface, components, rootId } };
  }

  if (envelope.updateDataModel) {
    const payload = envelope.updateDataModel;
    const surface = current[payload.surfaceId];
    if (!surface) {
      return current;
    }
    return {
      ...current,
      [payload.surfaceId]: { ...surface, dataModel: writeModelPath(surface.dataModel, payload.path, payload.value) },
    };
  }

  if (envelope.deleteSurface) {
    if (!(envelope.deleteSurface.surfaceId in current)) {
      return current;
    }
    const next = { ...current };
    delete next[envelope.deleteSurface.surfaceId];
    return next;
  }

  return current;
}

/** 读取 `/a/b` 形态的数据模型路径；缺路径或中途不是对象时返回 undefined。 */
export function readModelPath(model: JsonObject, path: string): JsonValue | undefined {
  let cursor: JsonValue = model;
  for (const segment of path.split('/').filter(Boolean)) {
    if (typeof cursor !== 'object' || cursor === null || Array.isArray(cursor)) {
      return undefined;
    }
    cursor = cursor[segment];
  }
  return cursor;
}
