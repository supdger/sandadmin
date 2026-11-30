import { adminDelete, adminGet, adminPost, type AdminQuery } from '@/lib/adminClient';
import type { Dept } from './depts';
import type { DictItem, DictType } from './dict';
import type { EmptyResult, Id, Page } from './types';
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

export type RecycleList = Page<RecycleItem>;

export interface RecycleListQuery extends AdminQuery {
  keyword?: string;
  kind?: RecycleItem['kind'];
  page?: number;
  page_size?: number;
}

export function listRecycleItems(query?: RecycleListQuery): Promise<RecycleList> {
  return adminGet<RecycleList>('/recycle-bin/items', { query });
}

export function restoreRecycleItem(id: Id): Promise<EmptyResult> {
  return adminPost<EmptyResult>(`/recycle-bin/items/${encodeURIComponent(id)}/restore`);
}

export function purgeRecycleItem(id: Id): Promise<EmptyResult> {
  return adminDelete<EmptyResult>(`/recycle-bin/items/${encodeURIComponent(id)}`);
}
