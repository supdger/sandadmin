import { adminGet, adminPut } from '@/lib/adminClient';

export type SystemParamValue = string | number;

export interface SystemParam {
  key: string;
  name: string;
  description: string;
  input_kind: 'text' | 'number';
  value: SystemParamValue;
  min?: number;
  max?: number;
  unit?: string;
  update_time: string;
}

export interface SystemParamList {
  items: SystemParam[];
}

export function listSystemParams(): Promise<SystemParamList> {
  return adminGet<SystemParamList>('/params');
}

export function updateSystemParams(values: Record<string, SystemParamValue>): Promise<SystemParamList> {
  return adminPut<SystemParamList>('/params', { values });
}
