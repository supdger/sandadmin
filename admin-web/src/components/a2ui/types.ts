export type JsonPrimitive = string | number | boolean | null;
export type JsonValue = JsonPrimitive | JsonValue[] | { [key: string]: JsonValue };
export type JsonObject = { [key: string]: JsonValue };

export const A2UI_CATALOG_ID = 'https://a2ui.org/specification/v1_0/catalogs/basic/catalog.json';

export type A2uiComponentKind = 'Card' | 'Column' | 'Row' | 'List' | 'Text' | 'Divider' | 'Button';

export interface A2uiActionEvent {
  name: string;
  userMessage?: string;
  context?: JsonObject;
}

export interface A2uiComponent {
  id: string;
  component: A2uiComponentKind;
  child?: string;
  children?: string[] | { componentId: string; path: string };
  text?: string;
  variant?: string;
  justify?: string;
  align?: string;
  direction?: 'vertical' | 'horizontal';
  axis?: 'horizontal' | 'vertical';
  weight?: number;
  action?: { event: A2uiActionEvent };
}

export interface A2uiCreateSurface {
  surfaceId: string;
  catalogId?: string;
  sendDataModel?: boolean;
  components?: A2uiComponent[];
  dataModel?: JsonObject;
}

export interface A2uiUpdateComponents {
  surfaceId: string;
  components: A2uiComponent[];
}

export interface A2uiModelUpdate {
  surfaceId: string;
  path?: string;
  value: JsonValue;
}

export interface A2uiDeleteSurface {
  surfaceId: string;
}

export interface A2uiEnvelope {
  version: '1.0';
  createSurface?: A2uiCreateSurface;
  updateComponents?: A2uiUpdateComponents;
  updateDataModel?: A2uiModelUpdate;
  deleteSurface?: A2uiDeleteSurface;
}

export interface A2uiSurface {
  surfaceId: string;
  catalogId?: string;
  sendDataModel: boolean;
  components: Record<string, A2uiComponent>;
  rootId: string | null;
  dataModel: JsonObject;
}

export type A2uiSurfaceMap = Record<string, A2uiSurface>;

export interface A2uiActionDispatch extends A2uiActionEvent {
  surfaceId: string;
}
