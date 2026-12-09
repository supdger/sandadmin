import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { Schedule, ScheduleRun } from '@/api/v1/schedules';
import { failV1, okV1, requirePermission, v1Base } from './_v1';

/**
 * 定时任务只读演示：静态种子，不写 localStorage——没有任何写接口，
 * 刷新后看到的内容天然一致。执行周期与失败原因在种子里直接写成
 * 白话，页面不做 cron/freq 到中文的转换。
 *
 * 时间一律不带时区偏移：页面按本地墙钟时间展示，带偏移的 ISO 串
 * 在非东八区打开时会换算成别的钟点，出现「每天 01:00 却 09:00 执行」
 * 这类自相矛盾；不带偏移则按原样展示，任何时区看都与执行周期一致。
 * 种子时间围绕 2026-11-30（周一）设置，贴近演示验收时间。
 */

const seedSchedules: Schedule[] = [
  {
    code: 'system:cleanup-expired-files',
    name: '清理过期文件',
    description: '删掉超过保留期的临时文件和过期导出结果',
    source_label: '系统自带',
    schedule_text: '每天 03:30',
    status: 'enabled',
    last_run_time: '2026-11-30T03:30:00',
    last_run_succeeded: true,
    next_run_time: '2026-12-01T03:30:00',
  },
  {
    code: 'system:backup-database',
    name: '备份数据库',
    description: '把业务数据打包存到备份存储，出问题时可以恢复',
    source_label: '系统自带',
    schedule_text: '每天 01:00',
    status: 'enabled',
    last_run_time: '2026-11-30T01:00:00',
    last_run_succeeded: false,
    next_run_time: '2026-12-01T01:00:00',
  },
  {
    code: 'system:prebuild-partition',
    name: '预建下月数据分区',
    description: '提前建好下个月的流水账分区，保证月初写入不中断',
    source_label: '系统自带',
    schedule_text: '每月 1 日 02:00',
    status: 'enabled',
    last_run_time: '2026-11-01T02:00:00',
    last_run_succeeded: true,
    next_run_time: '2026-12-01T02:00:00',
  },
  {
    code: 'system:dispatch-notifications',
    name: '发送事件通知',
    description: '把积压在队列里的站内通知和发往其他系统的消息发出去',
    source_label: '系统自带',
    schedule_text: '每 10 分钟',
    status: 'enabled',
    last_run_time: '2026-11-30T10:20:00',
    last_run_succeeded: true,
    next_run_time: '2026-11-30T10:30:00',
  },
  {
    code: 'system:clean-recycle-bin',
    name: '清理回收站过期内容',
    description: '彻底删掉回收站里超过保留期的条目',
    source_label: '系统自带',
    schedule_text: '每周一 02:00',
    status: 'enabled',
    last_run_time: '2026-11-30T02:00:00',
    last_run_succeeded: true,
    next_run_time: '2026-12-07T02:00:00',
  },
  {
    code: 'plugin:demo:sync',
    name: '同步演示插件数据',
    description: '演示插件登记的定时同步，已在后台停用',
    source_label: '演示插件',
    schedule_text: '每小时',
    status: 'disabled',
    last_run_time: '2026-11-25T18:00:00',
    last_run_succeeded: true,
    next_run_time: null,
  },
];

function run(
  id: string,
  startTime: string,
  finishTime: string | null,
  state: ScheduleRun['state'],
  stageText: string,
  errorText: string | null,
): ScheduleRun {
  return {
    id,
    start_time: startTime,
    finish_time: finishTime,
    state,
    stage_text: stageText,
    error_text: errorText,
  };
}

const DONE_ALL = '全部步骤顺利完成';

// 失败原因统一带的下一步：用户自己处理不了，只能转给运维。
const ASK_OPS = '请把这条记录发给负责运维的同事处理。';

const seedRuns: Record<string, ScheduleRun[]> = {
  'system:cleanup-expired-files': [
    run('run-cleanup-003', '2026-11-30T03:30:00', '2026-11-30T03:31:20', 'succeeded', `${DONE_ALL}，清理出 12 个过期文件`, null),
    run('run-cleanup-002', '2026-11-29T03:30:00', '2026-11-29T03:30:58', 'succeeded', `${DONE_ALL}，清理出 8 个过期文件`, null),
    run('run-cleanup-001', '2026-11-28T03:30:00', '2026-11-28T03:31:02', 'succeeded', `${DONE_ALL}，没有需要清理的文件`, null),
  ],
  // 连续三次失败链条：都卡在写备份存储这一步，失败原因与卡点是同一个对象，再往前是一次成功。
  'system:backup-database': [
    run('run-backup-004', '2026-11-30T01:00:00', '2026-11-30T01:04:31', 'failed', '卡在第三步：把打包好的备份写入备份存储', `连接备份存储时中断。${ASK_OPS}`),
    run('run-backup-003', '2026-11-29T01:00:00', '2026-11-29T01:03:52', 'failed', '卡在第三步：把打包好的备份写入备份存储', `连接备份存储时中断。${ASK_OPS}`),
    run('run-backup-002', '2026-11-28T01:00:00', '2026-11-28T01:05:10', 'failed', '卡在第三步：把打包好的备份写入备份存储', `备份存储空间已满，写不进去。${ASK_OPS}`),
    run('run-backup-001', '2026-11-27T01:00:00', '2026-11-27T01:06:44', 'succeeded', DONE_ALL, null),
  ],
  'system:prebuild-partition': [
    run('run-partition-003', '2026-11-01T02:00:00', '2026-11-01T02:00:40', 'succeeded', `${DONE_ALL}，12 月份的分区已建好`, null),
    run('run-partition-002', '2026-10-01T02:00:00', '2026-10-01T02:00:38', 'succeeded', `${DONE_ALL}，11 月份的分区已建好`, null),
    run('run-partition-001', '2026-09-01T02:00:00', '2026-09-01T02:00:41', 'succeeded', `${DONE_ALL}，10 月份的分区已建好`, null),
  ],
  'system:dispatch-notifications': [
    run('run-notify-005', '2026-11-30T10:20:00', '2026-11-30T10:20:08', 'succeeded', `${DONE_ALL}，发出 3 条通知`, null),
    run('run-notify-004', '2026-11-30T10:10:00', '2026-11-30T10:10:05', 'succeeded', `${DONE_ALL}，没有待发送的通知`, null),
    run('run-notify-003', '2026-11-30T10:00:00', '2026-11-30T10:00:12', 'succeeded', `${DONE_ALL}，发出 5 条通知`, null),
    run('run-notify-002', '2026-11-30T09:50:00', '2026-11-30T09:50:09', 'succeeded', `${DONE_ALL}，发出 1 条通知`, null),
    run('run-notify-001', '2026-11-30T09:40:00', '2026-11-30T09:40:06', 'succeeded', `${DONE_ALL}，没有待发送的通知`, null),
  ],
  'system:clean-recycle-bin': [
    run('run-recycle-003', '2026-11-30T02:00:00', '2026-11-30T02:00:18', 'succeeded', `${DONE_ALL}，彻底删掉 2 条过期内容`, null),
    run('run-recycle-002', '2026-11-23T02:00:00', '2026-11-23T02:00:15', 'succeeded', `${DONE_ALL}，没有过期的内容`, null),
    run('run-recycle-001', '2026-11-16T02:00:00', '2026-11-16T02:00:21', 'succeeded', `${DONE_ALL}，彻底删掉 5 条过期内容`, null),
  ],
  'plugin:demo:sync': [
    run('run-demo-003', '2026-11-25T18:00:00', '2026-11-25T18:02:11', 'succeeded', DONE_ALL, null),
    run('run-demo-002', '2026-11-25T17:00:00', '2026-11-25T17:01:58', 'succeeded', DONE_ALL, null),
    run('run-demo-001', '2026-11-25T16:00:00', '2026-11-25T16:02:02', 'succeeded', DONE_ALL, null),
  ],
};

export default [
  http.get(`${v1Base}/schedules`, ({ request }) => {
    const auth = requirePermission(request, 'system:task:index');
    if ('response' in auth) return auth.response;
    return okV1({ items: seedSchedules.map((item) => structuredClone(item)) });
  }),

  http.get(`${v1Base}/schedules/:code/runs`, ({ request, params }) => {
    const auth = requirePermission(request, 'system:task:index');
    if ('response' in auth) return auth.response;
    const code = String(params.code);
    if (!seedSchedules.some((item) => item.code === code)) {
      return failV1(404, 'SCHEDULE_NOT_FOUND', '要查看的定时任务不存在或已被移除');
    }
    const items = (seedRuns[code] ?? []).map((item) => structuredClone(item));
    return okV1({ items });
  }),
] satisfies HttpHandler[];
