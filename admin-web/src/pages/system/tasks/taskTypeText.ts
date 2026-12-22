const TASK_TYPE_LABELS: Record<string, string> = {
  'user.export': '用户导出',
  'cleanup.files': '文件清理',
  // 老数据里出现过这个顺序；只用于把已有记录显示成白话。
  'file.cleanup': '文件清理',
};

const TASK_STAGE_LABELS: Record<string, string> = {
  queued: '排队中',
  exporting: '正在导出',
  done: '已完成',
  error: '失败',
  cancelled: '已取消',
};

/** 类型是接口内部标识，页面只给使用者看白话名称。 */
export function taskTypeLabel(type: string): string {
  return TASK_TYPE_LABELS[type] ?? '后台任务';
}

/** 地址栏里带内部标识时，输入框仍显示白话名称。 */
export function taskTypeInputValue(type: string): string {
  return TASK_TYPE_LABELS[type] ?? type;
}

/** 输入白话名称时换回接口需要的内部标识；不认识的内容原样传给后端校验。 */
export function taskTypeFilterValue(input: string): string {
  const trimmed = input.trim();
  const found = Object.entries(TASK_TYPE_LABELS).find(([, label]) => label === trimmed);
  return found?.[0] ?? trimmed;
}

/** 阶段正常是后端写好的白话；老数据/异常数据是英文标识时退回状态文案。 */
export function taskStageLabel(stage: string | null, fallback: string): string {
  if (!stage) {
    return '—';
  }
  if (/[\u4e00-\u9fff]/.test(stage)) {
    return stage;
  }
  return TASK_STAGE_LABELS[stage] ?? fallback;
}
