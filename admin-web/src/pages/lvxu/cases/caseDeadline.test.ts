import { describe, expect, it } from 'vitest';

import { getLvxuDeadlineState } from './caseDeadline';

const NOW = new Date('2026-12-19T12:00:00+08:00');
const DAY = 24 * 60 * 60 * 1000;

describe('getLvxuDeadlineState', () => {
  it('7 天内到期标为临期', () => {
    expect(getLvxuDeadlineState(new Date(NOW.getTime() + 3 * DAY).toISOString(), NOW)).toEqual({
      tone: 'soon',
      days: 3,
    });
  });

  it('超过 7 天不标临期', () => {
    expect(getLvxuDeadlineState(new Date(NOW.getTime() + 8 * DAY).toISOString(), NOW).tone).toBe('normal');
  });

  it('已过期标为逾期并计算天数', () => {
    expect(getLvxuDeadlineState(new Date(NOW.getTime() - 2 * DAY).toISOString(), NOW)).toEqual({
      tone: 'overdue',
      days: 2,
    });
  });

  it('空日期和坏日期都按无期限处理', () => {
    expect(getLvxuDeadlineState(null, NOW)).toEqual({ tone: 'none', days: null });
    expect(getLvxuDeadlineState('bad-date', NOW)).toEqual({ tone: 'none', days: null });
  });
});
