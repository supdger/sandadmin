import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { KnowledgeCollection, KnowledgeHit } from '@/api/v1/knowledge';
import { failV1, okV1, queryParam, requirePermission, v1Base } from './_v1';

const COLLECTIONS: KnowledgeCollection[] = [
  {
    id: '101',
    scope: 'lvxu:statute',
    name: 'statute_national',
    title: '律序国家法规库',
    engine: 'database',
    status: 1,
    document_count: 128,
    chunk_count: 2316,
  },
  {
    id: '102',
    scope: 'lvxu:case',
    name: 'case_archive',
    title: '律序案卷库',
    engine: 'database',
    status: 1,
    document_count: 46,
    chunk_count: 738,
  },
  {
    id: '103',
    scope: 'lvxu:statute',
    name: 'statute_local',
    title: '律序地方规定库',
    engine: 'vector_pg',
    status: 2,
    document_count: 35,
    chunk_count: 402,
  },
];

interface MockHit extends KnowledgeHit {
  scope: string;
  metadata: Record<string, string | number | boolean>;
}

const HITS: MockHit[] = [
  {
    index: 1,
    title: '劳动合同法 第三十九条',
    source_uri: 'lvxu://statute/labor-contract-law/39',
    snippet: '劳动者有下列情形之一的，用人单位可以解除劳动合同：在试用期间被证明不符合录用条件；严重违反用人单位的规章制度。',
    score: 0.9362,
    collection_id: '101',
    document_id: '1001',
    chunk_id: '2001',
    engine: 'database',
    scope: 'lvxu:statute',
    metadata: { law_level: 'national', effective: true },
  },
  {
    index: 2,
    title: '劳动合同解除案卷摘录',
    source_uri: 'lvxu://case/2026-018/section-3',
    snippet: '本案争议焦点为用人单位解除劳动合同是否符合法定程序，以及劳动者是否收到有效告知。',
    score: 0.8124,
    collection_id: '102',
    document_id: '1002',
    chunk_id: '2002',
    engine: 'database',
    scope: 'lvxu:case',
    metadata: { case_type: 'labor', closed: true },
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
