import { beforeEach, describe, expect, it } from 'vitest';

import { AdminApiError } from '@/lib/adminClient';
import { clearToken, setToken } from '@/lib/authToken';
import { listScheduleRuns, listSchedules } from './schedules';

beforeEach(() => {
  clearToken();
  setToken('mock-admin-token');
});

describe('v1 schedules API against MSW', () => {
  it('列表返回白话名称、执行周期和启停状态', async () => {
    const list = await listSchedules();
    expect(list.items.length).toBeGreaterThanOrEqual(5);
    const backup = list.items.find((item) => item.code === 'system:backup-database');
    expect(backup?.name).toBe('备份数据库');
    expect(backup?.schedule_text).toBe('每天 01:00');
    expect(backup?.last_run_succeeded).toBe(false);
    const stopped = list.items.find((item) => item.status === 'disabled');
    expect(stopped).toBeDefined();
  });

  it('执行记录含失败链条与白话卡点', async () => {
    const runs = await listScheduleRuns('system:backup-database');
    expect(runs.items.length).toBeGreaterThanOrEqual(3);
    const failed = runs.items.filter((item) => item.state === 'failed');
    expect(failed.length).toBeGreaterThanOrEqual(2);
    expect(failed[0].stage_text).toContain('卡在');
    expect(failed[0].error_text).toBeTruthy();
  });

  it('失败原因与卡点对象一致且带白话下一步', async () => {
    const runs = await listScheduleRuns('system:backup-database');
    const failed = runs.items.filter((item) => item.state === 'failed');
    for (const item of failed) {
      // 卡点在「写入备份存储」，失败原因也必须说备份存储，不能换成数据库。
      expect(item.stage_text).toContain('备份存储');
      expect(item.error_text).toContain('备份存储');
      expect(item.error_text).not.toContain('数据库');
      expect(item.error_text).toContain('请把这条记录发给负责运维的同事处理');
    }
  });

  it('种子文案无英文 webhook，上次执行时间与执行周期一致', async () => {
    const list = await listSchedules();
    for (const item of list.items) {
      expect(item.description ?? '').not.toContain('webhook');
      expect(item.name).not.toContain('webhook');
    }
    // 按周期执行的任务，上次执行时间的钟点必须与周期钟点相同。
    const backup = list.items.find((item) => item.code === 'system:backup-database');
    expect(backup?.schedule_text).toBe('每天 01:00');
    expect(backup?.last_run_time).toContain('T01:00:00');
    const cleanup = list.items.find((item) => item.code === 'system:cleanup-expired-files');
    expect(cleanup?.schedule_text).toBe('每天 03:30');
    expect(cleanup?.last_run_time).toContain('T03:30:00');
    const weekly = list.items.find((item) => item.code === 'system:clean-recycle-bin');
    expect(weekly?.schedule_text).toBe('每周一 02:00');
    expect(weekly?.last_run_time).toBe('2026-11-30T02:00:00');
    // 2026-11-30 是周一，与「每周一」一致。
    expect(new Date('2026-11-30T02:00:00').getDay()).toBe(1);
  });

  it('未登录返回 401', async () => {
    clearToken();
    const err = await listSchedules().catch((e: unknown) => e);
    expect(err).toBeInstanceOf(AdminApiError);
    expect((err as AdminApiError).httpStatus).toBe(401);
  });

  it('不存在的任务码查执行记录返回 404', async () => {
    const err = await listScheduleRuns('system:no-such-schedule').catch((e: unknown) => e);
    expect(err).toBeInstanceOf(AdminApiError);
    expect((err as AdminApiError).httpStatus).toBe(404);
    expect((err as AdminApiError).code).toBe('SCHEDULE_NOT_FOUND');
  });
});
