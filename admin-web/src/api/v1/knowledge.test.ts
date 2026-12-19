import { beforeEach, describe, expect, it } from 'vitest';

import { AdminApiError } from '@/lib/adminClient';
import { clearToken, setToken } from '@/lib/authToken';
import { listKnowledgeCollections, searchKnowledge } from './knowledge';

beforeEach(() => {
  clearToken();
  setToken('mock-admin-token');
});

describe('v1 knowledge API against MSW', () => {
  it('读取知识库集合并按 scope 过滤', async () => {
    const all = await listKnowledgeCollections();
    expect(all.items.length).toBeGreaterThan(1);

    const scoped = await listKnowledgeCollections('lvxu:statute');
    expect(scoped.items.length).toBeGreaterThan(0);
    expect(scoped.items.every((item) => item.scope === 'lvxu:statute')).toBe(true);
  });

  it('提交检索条件并返回切片标题、分数、来源与片段', async () => {
    const result = await searchKnowledge({
      scope: 'lvxu:statute',
      query: '劳动合同解除',
      limit: 5,
      filters: { law_level: 'national', effective: true },
    });

    expect(result.hits).toHaveLength(1);
    expect(result.hits[0].title).toContain('劳动合同法');
    expect(result.hits[0].score).toBeGreaterThan(0);
    expect(result.hits[0].source_uri).toContain('lvxu://');
    expect(result.hits[0].snippet).toContain('用人单位');
  });

  it('元数据过滤不匹配时返回空结果', async () => {
    const result = await searchKnowledge({
      scope: 'lvxu:statute',
      query: '劳动合同解除',
      limit: 5,
      filters: { law_level: 'local' },
    });

    expect(result.hits).toHaveLength(0);
  });

  it('缺少查询词时透传后端校验错误', async () => {
    const err = await searchKnowledge({ scope: 'lvxu:statute', query: '' }).catch(
      (error: unknown) => error,
    );

    expect(err).toBeInstanceOf(AdminApiError);
    expect((err as AdminApiError).httpStatus).toBe(400);
    expect((err as AdminApiError).fields?.query?.[0]).toContain('查询词');
  });

  it('返回条数超过服务端上限时透传校验错误', async () => {
    const err = await searchKnowledge({ scope: 'lvxu:statute', query: '劳动合同', limit: 21 }).catch(
      (error: unknown) => error,
    );

    expect(err).toBeInstanceOf(AdminApiError);
    expect((err as AdminApiError).httpStatus).toBe(400);
    expect((err as AdminApiError).fields?.limit?.[0]).toContain('1 到 20');
  });
});
