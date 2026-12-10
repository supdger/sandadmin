import type { HttpHandler } from 'msw';

import type { RecycleItem } from '@/api/v1/recycle';
import { isRecord, readStorageJson, removeStorage, replaceArray, writeStorageJson } from './_mockStorage';
import { registerV1Resetter } from './_v1data';

const RECYCLE_STORAGE_KEY = 'sandadmin.mock.v1.recycle';

const seedRecycleItems: RecycleItem[] = [];
export const mockRecycleItems: RecycleItem[] = [];

function isRecycleItemRecord(value: unknown): value is RecycleItem {
  if (!isRecord(value)) return false;
  const kind = value.kind;
  return (
    typeof value.id === 'string' &&
    typeof value.title === 'string' &&
    typeof value.delete_time === 'string' &&
    (kind === 'dept' || kind === 'post' || kind === 'dict_type' || kind === 'dict_item') &&
    ((kind === 'dept' && isRecord(value.dept)) ||
      (kind === 'post' && isRecord(value.post) && Array.isArray(value.user_ids)) ||
      (kind === 'dict_type' && isRecord(value.dict_type) && Array.isArray(value.items)) ||
      (kind === 'dict_item' && isRecord(value.dict_item)))
  );
}

function hydrateRecycleMock(): void {
  const stored = readStorageJson(RECYCLE_STORAGE_KEY);
  if (Array.isArray(stored) && stored.every(isRecycleItemRecord)) {
    replaceArray(mockRecycleItems, stored);
  }
}

export function persistRecycleMock(): void {
  writeStorageJson(RECYCLE_STORAGE_KEY, mockRecycleItems);
}

export function addRecycleRecord(record: RecycleItem): void {
  mockRecycleItems.unshift(structuredClone(record));
  persistRecycleMock();
}

export function removeRecycleRecord(id: string): RecycleItem | undefined {
  const index = mockRecycleItems.findIndex((item) => item.id === id);
  if (index < 0) {
    return undefined;
  }
  const [removed] = mockRecycleItems.splice(index, 1);
  persistRecycleMock();
  return removed;
}

function resetRecycleMock(): void {
  removeStorage(RECYCLE_STORAGE_KEY);
  replaceArray(mockRecycleItems, seedRecycleItems);
}

hydrateRecycleMock();
registerV1Resetter(resetRecycleMock);

// 聚合器会拍平每个兄弟文件的 default export——回收站数据模块不贡献 handler。
export default [] satisfies HttpHandler[];
