export type JsonPrimitive = string | number | boolean | null;
export type JsonValue = JsonPrimitive | JsonObject | JsonValue[];
export interface JsonObject {
  [key: string]: JsonValue;
}

export const A2UI_CATALOG_ID = 'https://sandadmin.local/a2ui/semi/v1';

export interface A2uiComponent {
  id: string;
  component: string;
  [key: string]: unknown;
}

export interface CreateSurfaceMessage {
  surfaceId: string;
  catalogId?: string;
  sendDataModel?: boolean;
  components?: A2uiComponent[];
  dataModel?: JsonObject;
}

export interface UpdateComponentsMessage {
  surfaceId: string;
  components: A2uiComponent[];
}

export interface UpdateModelMessage {
  surfaceId: string;
  path?: string;
  value: JsonValue;
}

export interface DeleteSurfaceMessage {
  surfaceId: string;
}

export interface A2uiEnvelope {
  version?: string;
  createSurface?: CreateSurfaceMessage;
  updateComponents?: UpdateComponentsMessage;
  updateDataModel?: UpdateModelMessage;
  deleteSurface?: DeleteSurfaceMessage;
}

export interface A2uiSurface {
  surfaceId: string;
  catalogId?: string;
  sendDataModel: boolean;
  components: Record<string, A2uiComponent>;
  dataModel: JsonObject;
}

export interface A2uiActionEvent {
  surfaceId: string;
  name: string;
  userMessage?: string;
  context?: Record<string, JsonValue>;
}
