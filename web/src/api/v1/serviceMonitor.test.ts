import { beforeEach, describe, expect, it } from 'vitest';

import { clearToken, setToken } from '@/lib/authToken';
import { getServiceMonitor } from './serviceMonitor';

beforeEach(() => {
  clearToken();
  setToken('mock-admin-token');
});

describe('v1 serviceMonitor API against MSW', () => {
  it('返回数据库、缓存、队列、存储四项状态', async () => {
    const report = await getServiceMonitor();
    expect(report.items.map((item) => item.key)).toEqual(['database', 'cache', 'queue', 'storage']);
  });

  it('种子里正常与异常混合，每项都有白话现状和建议', async () => {
    const report = await getServiceMonitor();
    const states = new Set(report.items.map((item) => item.state));
    expect(states.has('normal')).toBe(true);
    expect(states.size).toBeGreaterThan(1);
    for (const item of report.items) {
      expect(item.summary.length).toBeGreaterThan(0);
      expect(item.suggestion.length).toBeGreaterThan(0);
      expect(item.checked_time.length).toBeGreaterThan(0);
      // 现状与建议必须白话，不出现「命中率」「进程」这类技术化措辞。
      expect(item.summary + item.suggestion).not.toContain('命中率');
      expect(item.summary + item.suggestion).not.toContain('进程');
    }
  });

  it('检查时间贴近演示验收时间', async () => {
    const report = await getServiceMonitor();
    for (const item of report.items) {
      expect(item.checked_time.startsWith('2026-11')).toBe(true);
    }
  });
});
