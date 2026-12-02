import type { HttpHandler } from 'msw';
import { http } from 'msw';

import type { ProductionStatus } from '@/api/v1/productionStatus';
import { okV1, requirePermission, v1Base } from './_v1';

// 生产查看页是纯只读演示：静态种子，不走 localStorage 持久化。
const seed: ProductionStatus = {
  current_version: '1.0.0',
  latest_version: '1.1.0',
  update_available: true,
  plugins: [
    {
      code: 'flow',
      name: '流程审批',
      purpose: '请假、报销这类事在网上走审批，不用纸面条子',
      version: '2.1.0',
      requires_base: '底座 1.0 到 1 系列版本',
      run_state: 'running',
      guide_markdown: [
        '# 流程审批使用说明',
        '',
        '这个插件用来在网上提交和审批各种申请。',
        '',
        '## 怎么提交一个申请',
        '',
        '1. 如果你已经有审批权限，打开左侧菜单里的「审批」；看不到时请管理员给你开通。',
        '2. 点「新建申请」，选申请类型。',
        '3. 填好内容，点「提交」。',
        '4. 等审批人处理，结果会通知你。',
        '',
        '## 常见问题',
        '',
        '| 问题 | 怎么办 |',
        '| --- | --- |',
        '| 提交后想改 | 撤回后重新提交 |',
        '| 一直没人审 | 提醒审批人，或联系负责同事 |',
        '| 找不到审批菜单 | 请管理员给你开通权限 |',
      ].join('\n'),
    },
    {
      code: 'stats',
      name: '数据看板',
      purpose: '把经营数字画成图表，一眼看清近况',
      version: '1.4.2',
      requires_base: '底座 1.0 到 1 系列版本',
      run_state: 'running',
      guide_markdown: [
        '# 数据看板使用说明',
        '',
        '打开左侧菜单里的「看板」就能看数字。',
        '',
        '1. 上面选时间范围。',
        '2. 数字每天有延迟，当天上午看的是昨天的。',
      ].join('\n'),
    },
    {
      code: 'wechat',
      name: '微信互通',
      purpose: '把提醒消息推到微信里，人在外面也能收到',
      version: '0.9.5',
      requires_base: '底座 1.0 到 1 系列版本',
      run_state: 'abnormal',
      guide_markdown: [
        '# 微信互通使用说明',
        '',
        '绑定微信后，审批结果和系统提醒会推到你的微信。',
        '',
        '1. 让管理员在后台给你开绑定。',
        '2. 用微信扫码完成绑定。',
      ].join('\n'),
    },
    {
      code: 'signin',
      name: '打卡签到',
      purpose: '员工上下班在手机上打卡，月底自动汇总',
      version: '1.1.0',
      requires_base: '底座 1.0 到 1 系列版本',
      run_state: 'running',
      guide_markdown: [
        '# 打卡签到使用说明',
        '',
        '1. 员工在手机端点「打卡」。',
        '2. 月底在「签到汇总」里看统计。',
      ].join('\n'),
    },
  ],
};

export default [
  http.get(`${v1Base}/production/status`, ({ request }) => {
    const auth = requirePermission(request, ['system:plugin:index', 'system:update:index']);
    if ('response' in auth) return auth.response;
    return okV1(structuredClone(seed));
  }),
] satisfies HttpHandler[];
