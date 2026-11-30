import { adminDelete, adminGet, adminPost } from '@/lib/adminClient';
import type { Dept } from './depts';
import type { DictItem, DictType } from './dict';
import type { EmptyResult, Id } from './types';
import type { Post } from './posts';

interface RecycleBase {
  id: Id;
  title: string;
  delete_time: string;
}

export type RecycleItem = RecycleBase &
  (
    | { kind: 'dept'; dept: Dept }
    | { kind: 'post'; post: Post; user_ids: Id[] }
    | { kind: 'dict_type'; dict_type: DictType; items: DictItem[] }
    | { kind: 'dict_item'; dict_item: DictItem }
  );

export interface RecycleList {
  items: RecycleItem[];
}

export function listRecycleItems(): Promise<RecycleList> {
  return adminGet<RecycleList>('/recycle-bin/items');
}

export function restoreRecycleItem(id: Id): Promise<EmptyResult> {
  return adminPost<EmptyResult>(`/recycle-bin/items/${encodeURIComponent(id)}/restore`);
}

export function purgeRecycleItem(id: Id): Promise<EmptyResult> {
  return adminDelete<EmptyResult>(`/recycle-bin/items/${encodeURIComponent(id)}`);
}
