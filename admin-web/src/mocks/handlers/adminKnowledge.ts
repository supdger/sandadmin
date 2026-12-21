import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { KnowledgeCollection, KnowledgeDocument, KnowledgeHit } from '@/api/v1/knowledge';
import { failV1, okV1, queryParam, requirePermission, v1Base } from './_v1';

const COLLECTIONS: KnowledgeCollection[] = [
  {
    id: '101',
    scope: 'demo:docs',
    name: 'product_guides',
    title: '示例产品手册库',
    engine: 'database',
    status: 1,
    document_count: 128,
    chunk_count: 2316,
  },
  {
    id: '102',
    scope: 'demo:notes',
    name: 'meeting_notes',
    title: '示例会议纪要库',
    engine: 'database',
    status: 1,
    document_count: 46,
    chunk_count: 738,
  },
  {
    id: '103',
    scope: 'demo:docs',
    name: 'faq_archive',
    title: '示例常见问题库',
    engine: 'vector_pg',
    status: 2,
    document_count: 35,
    chunk_count: 402,
  },
];

interface MockDocument extends KnowledgeDocument {
  collection_id: string;
  content: string;
}

const SEED_DOCUMENT: MockDocument = {
  id: '1001',
  collection_id: '101',
  source_key: 'demo-onboarding-guide',
  title: '入职流程指南',
  source_uri: 'demo://docs/onboarding-guide',
  chunk_count: 8,
  version: 2,
  create_time: '2026-12-18T10:00:00+08:00',
  update_time: '2026-12-20T09:30:00+08:00',
  content: '新成员完成账号开通后，应在首个工作日完成安全培训并核对所属部门与岗位权限。',
};

const DOCUMENTS: MockDocument[] = [{ ...SEED_DOCUMENT }];

const CHUNK_DETAILS: Record<string, { content: string; document_index: number }> = {
  '2001': {
    content: '新成员完成账号开通后，应在首个工作日完成安全培训并核对所属部门与岗位权限。完整流程还包括门禁开通、设备领取、导师确认和第一周目标同步。',
    document_index: 0,
  },
  '2002': {
    content: '本次评审确认发布前必须完成自动化测试、静态检查与人工验收清单核对。未完成项需要写明负责人与截止时间。',
    document_index: 1,
  },
};

let documentSequence = 3000;

export function resetKnowledgeDocumentsMock(): void {
  DOCUMENTS.splice(0, DOCUMENTS.length, { ...SEED_DOCUMENT });
  documentSequence = 3000;
}

function isoNow(): string {
  return new Date().toISOString();
}

interface MockHit extends KnowledgeHit {
  scope: string;
  metadata: Record<string, string | number | boolean>;
}

const HITS: MockHit[] = [
  {
    index: 1,
    title: '入职流程指南 第三章',
    source_uri: 'demo://docs/onboarding-guide/3',
    snippet: '新成员完成账号开通后，应在首个工作日完成安全培训并核对所属部门与岗位权限。',
    score: 0.9362,
    collection_id: '101',
    document_id: '1001',
    chunk_id: '2001',
    engine: 'database',
    scope: 'demo:docs',
    metadata: { category: 'guide', published: true },
  },
  {
    index: 2,
    title: '季度评审纪要摘录',
    source_uri: 'demo://notes/2026-018/section-3',
    snippet: '本次评审确认发布前必须完成自动化测试、静态检查与人工验收清单核对。',
    score: 0.8124,
    collection_id: '102',
    document_id: '1002',
    chunk_id: '2002',
    engine: 'database',
    scope: 'demo:notes',
    metadata: { note_type: 'review', closed: true },
  },
];

function filtersMatch(hit: MockHit, filters: Record<string, unknown>): boolean {
  return Object.entries(filters).every(([key, value]) => hit.metadata[key] === value);
}

export default [
  http.get(`${v1Base}/ai/knowledge/collections`, ({ request }) => {
    const auth = requirePermission(request, 'ai:knowledge:index');
    if ('response' in auth) return auth.response;
    const scope = queryParam(new URL(request.url), 'scope');
    const items = scope ? COLLECTIONS.filter((item) => item.scope === scope) : COLLECTIONS;
    return okV1({ items });
  }),


  http.get(`${v1Base}/ai/knowledge/collections/:collection_id/documents`, ({ request, params }) => {
    const auth = requirePermission(request, 'ai:knowledge:index');
    if ('response' in auth) return auth.response;
    const collectionId = String(params.collection_id);
    if (!COLLECTIONS.some((item) => item.id === collectionId)) {
      return failV1(404, 'NOT_FOUND', '知识库不存在');
    }
    const items: KnowledgeDocument[] = DOCUMENTS.filter((item) => item.collection_id === collectionId);
    return okV1({ items });
  }),

  http.post(`${v1Base}/ai/knowledge/collections/:collection_id/documents`, async ({ request, params }) => {
    const auth = requirePermission(request, 'ai:knowledge-document:create');
    if ('response' in auth) return auth.response;
    const collectionId = String(params.collection_id);
    if (!COLLECTIONS.some((item) => item.id === collectionId)) {
      return failV1(404, 'NOT_FOUND', '知识库不存在');
    }
    const body = (await request.json()) as { title?: unknown; content?: unknown; replace?: unknown };
    if (typeof body.title !== 'string' || body.title.trim() === '') {
      return failV1(422, 'VALIDATION_FAILED', '文档内容不符合入库要求，请检查标题、正文和来源地址', {
        title: ['必填项未填写'],
      });
    }
    if (typeof body.content !== 'string' || body.content.trim() === '') {
      return failV1(422, 'VALIDATION_FAILED', '文档内容不符合入库要求，请检查标题、正文和来源地址', {
        content: ['必填项未填写'],
      });
    }
    const title = body.title.trim();
    if (body.replace !== undefined && typeof body.replace !== 'boolean') {
      return failV1(422, 'VALIDATION_FAILED', '参数格式不正确', {
        replace: ['参数格式不正确'],
      });
    }
    const existing = DOCUMENTS.find((item) => item.collection_id === collectionId && item.title === title);
    const now = isoNow();
    const chunkCount = Math.max(1, Math.ceil(body.content.length / 800));
    if (existing) {
      if (existing.content !== body.content && body.replace !== true) {
        return failV1(422, 'VALIDATION_FAILED', '文档内容不符合入库要求，请检查标题、正文和来源地址', {
          replace: ['已有同来源文档，确认后再替换旧切片'],
        });
      }
      if (existing.content === body.content) {
        return okV1({ document_id: existing.id, chunk_count: existing.chunk_count, changed: false });
      }
      existing.content = body.content;
      existing.chunk_count = chunkCount;
      existing.version += 1;
      existing.update_time = now;
      return okV1({ document_id: existing.id, chunk_count: chunkCount, changed: true });
    }
    documentSequence += 1;
    const document: MockDocument = {
      id: String(documentSequence),
      collection_id: collectionId,
      source_key: `manual-${documentSequence}-${collectionId}`,
      title,
      source_uri: '',
      chunk_count: chunkCount,
      version: 1,
      create_time: now,
      update_time: now,
      content: body.content,
    };
    DOCUMENTS.unshift(document);
    return okV1({ document_id: document.id, chunk_count: chunkCount, changed: true });
  }),

  http.get(`${v1Base}/ai/knowledge/chunks/:chunk_id`, ({ request, params }) => {
    const auth = requirePermission(request, 'ai:knowledge:search');
    if ('response' in auth) return auth.response;
    const chunkId = String(params.chunk_id);
    const hit = HITS.find((item) => item.chunk_id === chunkId) ?? HITS[0];
    const detail = CHUNK_DETAILS[chunkId] ?? {
      content: '这是命中切片的完整原文。它包含比摘要更多的上下文，便于用户核对回答依据。',
      document_index: 0,
    };
    const collection = COLLECTIONS.find((item) => item.id === hit.collection_id)!;
    const document = DOCUMENTS[detail.document_index] ?? DOCUMENTS[0];
    return okV1({
      id: chunkId,
      document_id: hit.document_id,
      collection_id: hit.collection_id,
      seq: 0,
      content: detail.content,
      token_count: detail.content.length,
      create_time: document.create_time,
      document_title: hit.title.replace(/ 第三章|摘录/g, ''),
      source_uri: hit.source_uri,
      collection_name: collection.name,
      collection_title: collection.title,
      scope: collection.scope,
    });
  }),

  http.post(`${v1Base}/ai/knowledge/search`, async ({ request }) => {
    const auth = requirePermission(request, 'ai:knowledge:search');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as {
      scope?: unknown;
      query?: unknown;
      limit?: unknown;
      filters?: unknown;
    };
    if (typeof body.scope !== 'string' || body.scope.trim() === '') {
      return failV1(400, 'INVALID_ARGUMENT', '知识库作用域非法', { scope: ['知识库作用域非法'] });
    }
    if (typeof body.query !== 'string' || body.query.trim() === '') {
      return failV1(400, 'INVALID_ARGUMENT', '请输入查询词', { query: ['请输入查询词'] });
    }
    const limit = typeof body.limit === 'number' ? body.limit : 5;
    if (!Number.isInteger(limit) || limit < 1 || limit > 20) {
      return failV1(400, 'INVALID_ARGUMENT', '返回条数必须在 1 到 20 之间', {
        limit: ['返回条数必须在 1 到 20 之间'],
      });
    }
    const filters =
      typeof body.filters === 'object' && body.filters !== null && !Array.isArray(body.filters)
        ? (body.filters as Record<string, unknown>)
        : {};
    const hits = HITS.filter((hit) => hit.scope === body.scope)
      .filter((hit) => filtersMatch(hit, filters))
      .slice(0, limit)
      .map((hit, index) => ({
        index: index + 1,
        title: hit.title,
        source_uri: hit.source_uri,
        snippet: hit.snippet,
        score: hit.score,
        collection_id: hit.collection_id,
        document_id: hit.document_id,
        chunk_id: hit.chunk_id,
        engine: hit.engine,
      }));
    return okV1({ hits });
  }),
] satisfies HttpHandler[];
