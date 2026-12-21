import { adminGet, adminPost } from '@/lib/adminClient';

/** AI 知识库集合；统计数字由后端按组织实时聚合下发。 */
export interface KnowledgeCollection {
  id: string;
  scope: string;
  name: string;
  title: string;
  engine: string;
  /** 1 启用 / 2 停用。 */
  status: number;
  document_count: number;
  chunk_count: number;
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

export interface KnowledgeDocument {
  id: string;
  source_key: string;
  title: string;
  source_uri: string;
  chunk_count: number;
  version: number;
  create_time: string;
  update_time: string;
}

export interface KnowledgeDocumentList {
  items: KnowledgeDocument[];
}

export interface KnowledgeIngestRequest {
  title: string;
  content: string;
  source_key?: string;
  source_uri?: string;
  metadata?: KnowledgeFilters;
  replace?: boolean;
}

export interface KnowledgeIngestResult {
  document_id: string;
  chunk_count: number;
  changed: boolean;
}

export interface KnowledgeChunkDetail {
  id: string;
  document_id: string;
  collection_id: string;
  seq: number;
  content: string;
  token_count: number;
  create_time: string;
  document_title: string;
  source_uri: string;
  collection_name: string;
  collection_title: string;
  scope: string;
}

export function listKnowledgeCollections(scope?: string): Promise<KnowledgeCollectionList> {
  return adminGet<KnowledgeCollectionList>('/ai/knowledge/collections', {
    query: { scope },
  });
}

export function searchKnowledge(body: KnowledgeSearchRequest): Promise<KnowledgeSearchResult> {
  return adminPost<KnowledgeSearchResult>('/ai/knowledge/search', body);
}

export function listKnowledgeDocuments(collectionId: string): Promise<KnowledgeDocumentList> {
  return adminGet<KnowledgeDocumentList>(`/ai/knowledge/collections/${encodeURIComponent(collectionId)}/documents`);
}

export function ingestKnowledgeDocument(collectionId: string, body: KnowledgeIngestRequest): Promise<KnowledgeIngestResult> {
  return adminPost<KnowledgeIngestResult>(`/ai/knowledge/collections/${encodeURIComponent(collectionId)}/documents`, body);
}

export function readKnowledgeChunk(chunkId: string): Promise<KnowledgeChunkDetail> {
  return adminGet<KnowledgeChunkDetail>(`/ai/knowledge/chunks/${encodeURIComponent(chunkId)}`);
}
