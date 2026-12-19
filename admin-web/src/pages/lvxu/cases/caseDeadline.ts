const DAY_MS = 24 * 60 * 60 * 1000;
export const LVXU_DEADLINE_SOON_DAYS = 7;

export type LvxuDeadlineTone = 'none' | 'overdue' | 'soon' | 'normal';

export interface LvxuDeadlineState {
  tone: LvxuDeadlineTone;
  /** 剩余或逾期天数；当天到期为 0，无法计算时为 null。 */
  days: number | null;
}

/** 临期口径：已逾期红色；距到期不超过 7 天橙色；无效日期按无日期展示。 */
export function getLvxuDeadlineState(time: string | null | undefined, now = new Date()): LvxuDeadlineState {
  if (!time) {
    return { tone: 'none', days: null };
  }
  const deadline = new Date(time);
  if (Number.isNaN(deadline.getTime())) {
    return { tone: 'none', days: null };
  }
  const diff = deadline.getTime() - now.getTime();
  if (diff < 0) {
    return { tone: 'overdue', days: Math.max(1, Math.ceil(Math.abs(diff) / DAY_MS)) };
  }
  const days = Math.floor(diff / DAY_MS);
  if (diff <= LVXU_DEADLINE_SOON_DAYS * DAY_MS) {
    return { tone: 'soon', days };
  }
  return { tone: 'normal', days };
}
