import { env } from '@/config/env';

import type { FloorPlan, FloorPlanBinding, FloorPlanLayout, FloorPlanRevision } from './types';

export class FloorPlanError extends Error {
  constructor(
    message: string,
    public readonly code: string,
    public readonly status: number,
  ) {
    super(message);
    this.name = 'FloorPlanError';
  }
}

interface Envelope {
  code?: string;
  message?: string;
  data?: unknown;
}

function url(path: string): string {
  return `${env.apiBaseUrl.replace(/\/+$/, '')}${path}`;
}

async function request<T>(method: 'GET' | 'POST' | 'PUT', path: string, body?: unknown): Promise<T> {
  const headers: Record<string, string> = { Accept: 'application/json' };
  headers[env.csrfHeaderName] = env.csrfHeaderValue;
  if (body !== undefined) {
    headers['Content-Type'] = 'application/json';
  }
  let response: Response;
  try {
    response = await fetch(url(path), {
      method,
      headers,
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    throw new FloorPlanError('网络连接失败，请稍后再试', 'NETWORK_ERROR', 0);
  }
  let payload: Envelope | null = null;
  try {
    payload = (await response.json()) as Envelope;
  } catch {
    payload = null;
  }
  if (!response.ok) {
    throw new FloorPlanError(
      payload?.message || '操作失败，请稍后再试',
      payload?.code || 'UNKNOWN_ERROR',
      response.status,
    );
  }
  if (!payload || payload.code !== 'OK') {
    throw new FloorPlanError('服务返回内容无法识别', 'BAD_RESPONSE', response.status);
  }
  return payload.data as T;
}

function floorPath(floorNodeId: string): string {
  return `/plugins/sand-spatial/v1/floors/${encodeURIComponent(floorNodeId)}/plan`;
}

export function getFloorPlan(floorNodeId: string): Promise<FloorPlan> {
  return request<FloorPlan>('GET', floorPath(floorNodeId));
}

export interface SavePlanInput {
  expected_version: number;
  bg_file_id: string | null;
  bg_image_url: string | null;
  aspect_ratio: number | null;
  layout: FloorPlanLayout;
  bindings: FloorPlanBinding[];
}

export function saveFloorPlan(floorNodeId: string, input: SavePlanInput): Promise<FloorPlan> {
  return request<FloorPlan>('PUT', floorPath(floorNodeId), input);
}

export async function listFloorPlanRevisions(floorNodeId: string): Promise<FloorPlanRevision[]> {
  const result = await request<{ items: FloorPlanRevision[] }>('GET', `${floorPath(floorNodeId)}/revisions`);
  return result.items;
}

export function restoreFloorPlanRevision(
  floorNodeId: string,
  revisionId: string,
  expectedVersion: number,
): Promise<FloorPlan> {
  return request<FloorPlan>(
    'POST',
    `${floorPath(floorNodeId)}/revisions/${encodeURIComponent(revisionId)}/restore`,
    { expected_version: expectedVersion },
  );
}
