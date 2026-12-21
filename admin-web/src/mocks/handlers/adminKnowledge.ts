import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { AiAgent } from '@/api/v1/ai';
import type { KnowledgeCollection, KnowledgeHit } from '@/api/v1/knowledge';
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
  http.get(`${v1Base}/ai/agents`, ({ request }) => {
    const auth = requirePermission(request, 'ai:conversation:index');
    if ('response' in auth) return auth.response;
    const items: AiAgent[] = [
      {
        key: 'demo.knowledge_assistant',
        owner: 'demo',
        title: '示例知识助手',
        description: '开发演示用知识库助手',
        tools: ['knowledge_search'],
        max_tier: 'read',
        model: null,
        knowledge_scopes: ['demo:docs', 'demo:notes'],
      },
    ];
    return okV1({ items });
  }),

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
