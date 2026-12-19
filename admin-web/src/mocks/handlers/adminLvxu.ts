import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { LvxuCase, LvxuCaseWrite } from '@/api/v1/lvxuCases';
import type { LvxuKnowledgeDocument, LvxuDocumentWrite } from '@/api/v1/lvxuKnowledge';
import { failV1, okV1, queryPage, queryParam, requirePermission, v1Base } from './_v1';
import { registerV1Resetter } from './_v1data';

const DAY = 24 * 60 * 60 * 1000;
const T0 = '2026-12-01T09:00:00+08:00';

let caseSeq = 4;
let documentSeq = 4;

const mockCases: LvxuCase[] = [
  {
    id: 'case-1',
    case_no: '（2026）鲁0202民初1001号',
    title: '张三与李四民间借贷纠纷',
    party_name: '张三、李四',
    cause: '民间借贷纠纷',
    stage: 'trial',
    stage_label: '审理',
    next_deadline_time: new Date(Date.now() + 3 * DAY).toISOString(),
    next_deadline_name: '举证期限',
    summary: '双方对还款期限与利息约定存在争议。',
    create_time: T0,
    update_time: T0,
  },
  {
    id: 'case-2',
    case_no: '（2026）鲁0202民初1002号',
    title: '王五劳动争议',
    party_name: '王五、某科技公司',
    cause: '劳动争议',
    stage: 'judgment',
    stage_label: '判决',
    next_deadline_time: new Date(Date.now() - 2 * DAY).toISOString(),
    next_deadline_name: '上诉期限',
    summary: '一审判决已送达，需跟踪上诉期。',
    create_time: T0,
    update_time: T0,
  },
  {
    id: 'case-3',
    case_no: '（2026）鲁0202执2001号',
    title: '赵六合同执行案',
    party_name: '赵六、某贸易公司',
    cause: '合同纠纷',
    stage: 'enforcement',
    stage_label: '执行',
    next_deadline_time: new Date(Date.now() + 20 * DAY).toISOString(),
    next_deadline_name: '财产反馈',
    summary: '等待法院反馈被执行人财产线索。',
    create_time: T0,
    update_time: T0,
  },
];

const mockDocuments: LvxuKnowledgeDocument[] = [
  {
    id: 'doc-1',
    scope: 'lvxu:statute',
    source_key: 'civil-188',
    title: '民法典 第一百八十八条',
    source_uri: '/lvxu/statute/civil-188',
    chunk_state: 'succeeded',
    chunk_count: 3,
    error_message: null,
    create_time: T0,
    update_time: T0,
  },
  {
    id: 'doc-2',
    scope: 'lvxu:statute',
    source_key: 'civil-509',
    title: '民法典 第五百零九条',
    source_uri: '/lvxu/statute/civil-509',
    chunk_state: 'processing',
    chunk_count: 1,
    error_message: null,
    create_time: T0,
    update_time: T0,
  },
  {
    id: 'doc-3',
    scope: 'lvxu:case',
    source_key: 'case-2026-018-section-3',
    title: '劳动合同解除案卷摘录',
    source_uri: 'lvxu://case/2026-018/section-3',
    chunk_state: 'failed',
    chunk_count: 0,
    error_message: '材料里有一页无法识别，请重新上传清晰文本',
    create_time: T0,
    update_time: T0,
  },
];

const initialCases = structuredClone(mockCases);
const initialDocuments = structuredClone(mockDocuments);

function resetLvxuMock(): void {
  mockCases.splice(0, mockCases.length, ...structuredClone(initialCases));
  mockDocuments.splice(0, mockDocuments.length, ...structuredClone(initialDocuments));
  caseSeq = 4;
  documentSeq = 4;
}

registerV1Resetter(resetLvxuMock);

function getNowText(): string {
  return new Date().toISOString();
}

function paginateItems<T>(items: T[], url: URL) {
  const { page, page_size } = queryPage(url);
  const start = (page - 1) * page_size;
  return {
    items: items.slice(start, start + page_size),
    total: items.length,
    page,
    page_size,
  };
}

function validateCase(body: Partial<LvxuCaseWrite>): Record<string, string[]> {
  const fields: Record<string, string[]> = {};
  for (const key of ['case_no', 'title', 'party_name', 'cause', 'stage'] as const) {
    if (!body[key]?.trim()) {
      fields[key] = ['必填'];
    }
  }
  return fields;
}

export default [
  http.get(`${v1Base}/lvxu/cases`, ({ request }) => {
    const auth = requirePermission(request, 'lvxu:case:index');
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    const keyword = queryParam(url, 'keyword');
    const stage = queryParam(url, 'stage');
    const filtered = mockCases.filter((item) => {
      const keywordMatched = keyword
        ? [item.case_no, item.title, item.party_name, item.cause].some((value) => value.includes(keyword))
        : true;
      return keywordMatched && (!stage || item.stage === stage);
    });
    return okV1(paginateItems(filtered, url));
  }),

  http.post(`${v1Base}/lvxu/cases`, async ({ request }) => {
    const auth = requirePermission(request, 'lvxu:case:create');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as Partial<LvxuCaseWrite>;
    const fields = validateCase(body);
    if (Object.keys(fields).length > 0) {
      return failV1(422, 'VALIDATION_FAILED', '案件信息还没填完整', fields);
    }
    if (mockCases.some((item) => item.case_no === body.case_no?.trim())) {
      return failV1(422, 'VALIDATION_FAILED', '这个案号已经存在', { case_no: ['这个案号已经存在'] });
    }
    const item: LvxuCase = {
      id: `case-${caseSeq++}`,
      case_no: body.case_no!.trim(),
      title: body.title!.trim(),
      party_name: body.party_name!.trim(),
      cause: body.cause!.trim(),
      stage: body.stage!.trim(),
      stage_label: undefined,
      next_deadline_time: body.next_deadline_time ?? null,
      next_deadline_name: body.next_deadline_name ?? null,
      summary: body.summary ?? '',
      create_time: getNowText(),
      update_time: getNowText(),
    };
    mockCases.unshift(item);
    return okV1(item, { status: 201 });
  }),

  http.put(`${v1Base}/lvxu/cases/:id`, async ({ request, params }) => {
    const auth = requirePermission(request, 'lvxu:case:update');
    if ('response' in auth) return auth.response;
    const item = mockCases.find((row) => row.id === params.id);
    if (!item) {
      return failV1(404, 'NOT_FOUND', '案件不存在');
    }
    const body = (await request.json()) as Partial<LvxuCaseWrite>;
    const fields = validateCase({ ...item, ...body });
    if (Object.keys(fields).length > 0) {
      return failV1(422, 'VALIDATION_FAILED', '案件信息还没填完整', fields);
    }
    Object.assign(item, {
      case_no: body.case_no?.trim() ?? item.case_no,
      title: body.title?.trim() ?? item.title,
      party_name: body.party_name?.trim() ?? item.party_name,
      cause: body.cause?.trim() ?? item.cause,
      stage: body.stage?.trim() ?? item.stage,
      next_deadline_time: body.next_deadline_time === undefined ? item.next_deadline_time : body.next_deadline_time,
      next_deadline_name: body.next_deadline_name === undefined ? item.next_deadline_name : body.next_deadline_name,
      summary: body.summary ?? item.summary,
      update_time: getNowText(),
    });
    return okV1(item);
  }),

  http.get(`${v1Base}/lvxu/knowledge/documents`, ({ request }) => {
    const auth = requirePermission(request, 'lvxu:knowledge:index');
    if ('response' in auth) return auth.response;
    const url = new URL(request.url);
    const scope = queryParam(url, 'scope');
    const keyword = queryParam(url, 'keyword');
    const filtered = mockDocuments.filter((item) => {
      const keywordMatched = keyword
        ? [item.title, item.source_key, item.source_uri ?? ''].some((value) => value.includes(keyword))
        : true;
      return keywordMatched && (!scope || item.scope === scope);
    });
    return okV1(paginateItems(filtered, url));
  }),

  http.post(`${v1Base}/lvxu/knowledge/documents`, async ({ request }) => {
    const auth = requirePermission(request, 'lvxu:knowledge:create');
    if ('response' in auth) return auth.response;
    const body = (await request.json()) as Partial<LvxuDocumentWrite>;
    const fields: Record<string, string[]> = {};
    if (!body.scope?.trim()) fields.scope = ['必填'];
    if (!body.source_key?.trim()) fields.source_key = ['必填'];
    if (!body.title?.trim()) fields.title = ['必填'];
    if (!body.content?.trim()) fields.content = ['必填'];
    if (Object.keys(fields).length > 0) {
      return failV1(422, 'VALIDATION_FAILED', '材料还没填完整', fields);
    }
    if (mockDocuments.some((item) => item.scope === body.scope && item.source_key === body.source_key)) {
      return failV1(422, 'VALIDATION_FAILED', '这份材料已经录入过', { source_key: ['这份材料已经录入过'] });
    }
    const item: LvxuKnowledgeDocument = {
      id: `doc-${documentSeq++}`,
      scope: body.scope!.trim(),
      source_key: body.source_key!.trim(),
      title: body.title!.trim(),
      source_uri: body.source_uri ?? null,
      chunk_state: 'pending',
      chunk_count: 0,
      error_message: null,
      create_time: getNowText(),
      update_time: getNowText(),
    };
    mockDocuments.unshift(item);
    return okV1(item, { status: 201 });
  }),
] satisfies HttpHandler[];
