import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { ServiceMonitorItem } from '@/api/v1/serviceMonitor';
import { okV1, requirePermission, v1Base } from './_v1';

// 静态只读种子：混合正常与异常，一页内同时能看到三种状态。
// checked_time 不带时区偏移，按本地墙钟时间原样展示（原因同定时任务种子）。
const CHECKED_TIME = '2026-11-30T09:20:00';

const seedItems: ServiceMonitorItem[] = [
  {
    key: 'database',
    state: 'normal',
    summary: '连接正常，读写都在正常时间内完成',
    suggestion: '不用处理，保持日常巡检即可',
    checked_time: CHECKED_TIME,
  },
  {
    key: 'cache',
    state: 'normal',
    summary: '临时数据读取很快，运行正常',
    suggestion: '不用处理，保持日常巡检即可',
    checked_time: CHECKED_TIME,
  },
  {
    key: 'queue',
    state: 'warning',
    summary: '有 136 条任务排队等待处理，比平时偏多',
    suggestion: '先观察排队数量是否继续增加；持续增长请联系负责运维的同事检查后台程序是否都在运行',
    checked_time: CHECKED_TIME,
  },
  {
    key: 'storage',
    state: 'danger',
    summary: '已用 92%，预计还能用 3 天',
    suggestion: '尽快清理不再需要的旧文件，或联系负责运维的同事扩容，写满后上传会失败',
    checked_time: CHECKED_TIME,
  },
];

export default [
  http.get(`${v1Base}/service-monitor`, ({ request }) => {
    const auth = requirePermission(request, 'system:monitor:index');
    if ('response' in auth) return auth.response;
    return okV1({ items: seedItems.map((item) => ({ ...item })) });
  }),
] satisfies HttpHandler[];
