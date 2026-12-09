import type { HttpHandler } from 'msw';

import type { AuditLog } from '@/api/v1/auditLogs';
import type { LoginLog } from '@/api/v1/loginLogs';
import type { OnlineUser } from '@/api/v1/onlineUsers';

function hoursAgo(hours: number): string {
  return new Date(Date.now() - hours * 3_600_000).toISOString();
}

function minutesAgo(minutes: number): string {
  return new Date(Date.now() - minutes * 60_000).toISOString();
}

export interface MockLoginLog extends LoginLog {
  owner_username: string | null;
}

/**
 * 演示数据在写入侧就脱敏；页面不再保存可还原的明文。
 * 地区只使用解析结果、内网地址或未知地区三档，不补猜城市。
 */
export const mockLoginLogs: MockLoginLog[] = [
  {
    id: 'login-001',
    username_input: 'ad***n',
    owner_username: 'admin',
    nickname: '管理员',
    succeeded: true,
    reason: null,
    ip: '121.32.*.*',
    location: '山东青岛',
    device_label: '苹果电脑上的浏览器',
    login_time: hoursAgo(1),
  },
  {
    id: 'login-002',
    username_input: 'zh***san',
    owner_username: 'zhangsan',
    nickname: '张三',
    succeeded: true,
    reason: null,
    ip: '10.*.*.*',
    location: '内网地址',
    device_label: '微软电脑上的浏览器',
    login_time: hoursAgo(3),
  },
  {
    id: 'login-003',
    username_input: 'vi***er',
    owner_username: 'viewer',
    nickname: '只读用户',
    succeeded: true,
    reason: null,
    ip: '172.16.*.*',
    location: '内网地址',
    device_label: '手机上的系统浏览器',
    login_time: hoursAgo(6),
  },
  {
    id: 'login-004',
    username_input: 'ad***n',
    owner_username: 'admin',
    nickname: '管理员',
    succeeded: false,
    reason: 'otp_invalid',
    ip: '121.32.*.*',
    location: '山东青岛',
    device_label: '苹果电脑上的浏览器',
    login_time: hoursAgo(9),
  },
  {
    id: 'login-005',
    username_input: 'li***i',
    owner_username: 'lisi',
    nickname: '李四',
    succeeded: false,
    reason: 'bad_password',
    ip: '*.*.*.*',
    location: '未知地区',
    device_label: '未知设备',
    login_time: hoursAgo(28),
  },
  {
    id: 'login-006',
    username_input: 'no***ser',
    owner_username: null,
    nickname: null,
    succeeded: false,
    reason: 'user_not_found',
    ip: '203.119.*.*',
    location: '未知地区',
    device_label: '未知设备',
    login_time: hoursAgo(31),
  },
];

export const mockOnlineUsers: OnlineUser[] = [
  {
    id: 'session-zhangsan',
    user_id: 'user-zhangsan',
    nickname: '张三',
    location: '山东济南',
    device_type: 'computer',
    create_time: minutesAgo(24),
  },
  {
    id: 'session-lisi',
    user_id: 'user-lisi',
    nickname: '李四',
    location: '内网地址',
    device_type: 'phone',
    create_time: minutesAgo(48),
  },
  {
    id: 'session-wangwu',
    user_id: 'user-wangwu',
    nickname: '王五',
    location: '未知地区',
    device_type: 'tablet',
    create_time: minutesAgo(83),
  },
];

export const mockAuditLogs: AuditLog[] = [
  {
    id: 'audit-001',
    actor_name: '管理员',
    module: 'user',
    action_text: '停用了账号「张三」',
    target_label: '张三',
    succeeded: true,
    changes: [{ name: '使用状态', before: '启用', after: '停用' }],
    ip: '121.32.*.*',
    location: '山东青岛',
    device_label: '苹果电脑上的浏览器',
    create_time: hoursAgo(2),
  },
  {
    id: 'audit-002',
    actor_name: '李四',
    module: 'user',
    action_text: '修改了账号「李四」的联系方式',
    target_label: '李四',
    succeeded: true,
    changes: [
      { name: '手机号', before: '138****0002', after: '139****1202' },
      { name: '邮箱', before: 'li***@example.com', after: 'li***@company.com' },
    ],
    ip: '10.*.*.*',
    location: '内网地址',
    device_label: '微软电脑上的浏览器',
    create_time: hoursAgo(5),
  },
  {
    id: 'audit-003',
    actor_name: '管理员',
    module: 'dict',
    action_text: '修改了选项组「客户来源」',
    target_label: '客户来源',
    succeeded: true,
    changes: [{ name: '选项文案', before: '老客户介绍', after: '朋友介绍' }],
    ip: '121.32.*.*',
    location: '山东青岛',
    device_label: '苹果电脑上的浏览器',
    create_time: hoursAgo(8),
  },
  {
    id: 'audit-004',
    actor_name: '王五',
    module: 'setting',
    action_text: '修改了系统欢迎语',
    target_label: '外观与基础信息',
    succeeded: false,
    changes: [{ name: '欢迎语', before: '欢迎使用', after: '欢迎使用沙盒后台' }],
    ip: null,
    location: '未知地区',
    device_label: '未知设备',
    create_time: hoursAgo(12),
  },
  {
    id: 'audit-005',
    actor_name: '管理员',
    module: 'auth',
    action_text: '更换了登录凭证',
    target_label: '管理员',
    succeeded: true,
    changes: [{ name: '登录凭证', before: '[已打码]', after: '[已打码]' }],
    ip: '121.32.*.*',
    location: '山东青岛',
    device_label: '苹果电脑上的浏览器',
    create_time: hoursAgo(30),
  },
  {
    id: 'audit-006',
    actor_name: '系统',
    module: 'schedule',
    action_text: '完成了每晚数据备份',
    target_label: '数据备份',
    succeeded: true,
    changes: [],
    ip: null,
    location: '内网地址',
    device_label: '后台服务',
    create_time: hoursAgo(34),
  },
];

// 聚合器会拍平每个兄弟文件的 default export——数据模块不贡献 handler。
export default [] satisfies HttpHandler[];
