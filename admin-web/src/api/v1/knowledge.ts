import { adminGet, adminPost } from '@/lib/adminClient';

/** AI 知识库集合；统计字段预留给检索引擎扩展，接口未下发时页面显示占位符。 */
export interface KnowledgeCollection {
  id: string;
  scope: string;
  name: string;
  title: string;
  engine: string;
  /** 1 启用 / 2 停用。 */
  status: number;
  document_count?: number | null;
  chunk_count?: number | null;
}

export interface KnowledgeCollectionList {
  items: KnowledgeCollection[];
}

export type KnowledgeFilterValue = string | number | boolean;
export type KnowledgeFilters = Record<string, KnowledgeFilterValue>;

export interface KnowledgeSearchRequest {
  scope: string;
  query: string;
  limit?: number;
  filters?: KnowledgeFilters;
}

export interface KnowledgeHit {
  index: number;
  title: string;
  source_uri: string;
  snippet: string;
  score: number;
  collection_id: string;
  document_id: string;
  chunk_id: string;
  engine: string;
}

export interface KnowledgeSearchResult {
  hits: KnowledgeHit[];
}

export function listKnowledgeCollections(scope?: string): Promise<KnowledgeCollectionList> {
  return adminGet<KnowledgeCollectionList>('/ai/knowledge/collections', {
    query: { scope },
  });
}

export function searchKnowledge(body: KnowledgeSearchRequest): Promise<KnowledgeSearchResult> {
  return adminPost<KnowledgeSearchResult>('/ai/knowledge/search', body);
}
