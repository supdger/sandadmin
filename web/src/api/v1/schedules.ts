import { adminGet } from '@/lib/adminClient';

import type { TaskState } from './types';

/**
 * 定时任务列表项（GET /schedules）。schedule_text 是后端翻好的
 * 白话执行周期，前端不再拼 cron 或 freq 枚举。
 */
export interface Schedule {
  code: string;
  name: string;
  description: string | null;
  /** 来源说明：宿主或插件名。 */
  source_label: string | null;
  schedule_text: string;
  status: 'enabled' | 'disabled';
  last_run_time: string | null;
  last_run_succeeded: boolean | null;
  next_run_time: string | null;
}

export interface ScheduleList {
  items: Schedule[];
}

/** 定时任务的一次执行记录（GET /schedules/{code}/runs）。 */
export interface ScheduleRun {
  id: string;
  start_time: string;
  finish_time: string | null;
  state: TaskState;
  /** 白话进展：成功时写做完了什么，失败时写卡在哪一步。 */
  stage_text: string;
  /** 白话失败原因，无英文与技术码；未失败为 null。 */
  error_text: string | null;
}

export interface ScheduleRunList {
  items: ScheduleRun[];
}

export function listSchedules(): Promise<ScheduleList> {
  return adminGet<ScheduleList>('/schedules');
}

export function listScheduleRuns(code: string): Promise<ScheduleRunList> {
  return adminGet<ScheduleRunList>(`/schedules/${encodeURIComponent(code)}/runs`);
}
