import { adminGet, adminPost } from '@/lib/adminClient';
import type { Page } from './types';

/** 律序知识库文档；scope 只允许 lvxu 名下的法规与案卷两类。 */
export interface LvxuKnowledgeDocument {
  id: string;
  scope: string;
  source_key: string;
  title: string;
  source_uri: string | null;
  chunk_state: string;
  chunk_count: number;
  error_message?: string | null;
  create_time: string;
  update_time: string;
}

export interface LvxuDocumentQuery {
  scope?: string;
  keyword?: string;
  page?: number;
  page_size?: number;
}

export interface LvxuDocumentWrite {
  scope: string;
  source_key: string;
  title: string;
  content: string;
  source_uri?: string | null;
  metadata?: Record<string, string | number | boolean>;
}

export function listLvxuKnowledgeDocuments(
  params: LvxuDocumentQuery,
): Promise<Page<LvxuKnowledgeDocument>> {
  return adminGet<Page<LvxuKnowledgeDocument>>('/lvxu/knowledge/documents', {
    query: {
      scope: params.scope,
      keyword: params.keyword,
      page: params.page,
      page_size: params.page_size,
    },
  });
}

export function createLvxuKnowledgeDocument(
  body: LvxuDocumentWrite,
): Promise<LvxuKnowledgeDocument> {
  return adminPost<LvxuKnowledgeDocument>('/lvxu/knowledge/documents', body);
}
