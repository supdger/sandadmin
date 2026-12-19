import { adminGet, adminPost, adminPut } from '@/lib/adminClient';
import type { Page } from './types';

/** 律序案件列表行；阶段值由服务端按业务枚举下发，前端不擅自改写字段名。 */
export interface LvxuCase {
  id: string;
  case_no: string;
  title: string;
  party_name: string;
  cause: string;
  stage: string;
  stage_label?: string;
  next_deadline_time: string | null;
  next_deadline_name?: string | null;
  summary?: string;
  create_time: string;
  update_time: string;
}

export interface LvxuCaseQuery {
  keyword?: string;
  stage?: string;
  page?: number;
  page_size?: number;
}

export interface LvxuCaseWrite {
  case_no: string;
  title: string;
  party_name: string;
  cause: string;
  stage: string;
  next_deadline_time?: string | null;
  next_deadline_name?: string | null;
  summary?: string;
}

export type LvxuCaseUpdate = Partial<LvxuCaseWrite>;

export function listLvxuCases(params: LvxuCaseQuery): Promise<Page<LvxuCase>> {
  return adminGet<Page<LvxuCase>>('/lvxu/cases', {
    query: {
      keyword: params.keyword,
      stage: params.stage,
      page: params.page,
      page_size: params.page_size,
    },
  });
}

export function createLvxuCase(body: LvxuCaseWrite): Promise<LvxuCase> {
  return adminPost<LvxuCase>('/lvxu/cases', body);
}

export function updateLvxuCase(id: string, body: LvxuCaseUpdate): Promise<LvxuCase> {
  return adminPut<LvxuCase>(`/lvxu/cases/${encodeURIComponent(id)}`, body);
}
