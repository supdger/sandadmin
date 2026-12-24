export default {
  loginTitle: '登录日志',
  loginSubtitle: '查看每次登录尝试；账号、手机号、邮箱和 IP 已做脱敏',
  auditTitle: '操作日志',
  auditSubtitle: '查看后台关键操作记录；日志只读，不能修改或删除',

  filters: {
    keywordLogin: '搜索登录账号',
    keywordAudit: '搜索操作人、说明或对象',
    resultAll: '全部结果',
    success: '成功',
    failed: '失败',
    moduleAll: '全部模块',
    startDate: '开始日期',
    endDate: '结束日期',
    clear: '清空筛选条件',
  },

  table: {
    username: '登录账号',
    result: '结果',
    reason: '失败原因',
    ip: 'IP 地址',
    location: '登录地点',
    device: '设备',
    loginTime: '登录时间',
    actor: '操作人',
    action: '操作',
    target: '对象',
    module: '模块',
    createTime: '操作时间',
    detail: '详情',
    userAgent: '浏览器信息',
    requestId: '请求编号',
  },

  result: {
    success: '成功',
    failed: '失败',
  },

  reasons: {
    captcha_failed: '验证码没有通过',
    user_not_found: '账号或密码不正确',
    disabled: '账号已停用',
    bad_password: '账号或密码不正确',
  },

  detail: {
    title: '日志详情',
    changes: '变更内容',
    noChanges: '没有记录变更内容',
    close: '关闭',
  },

  empty: {
    loginTitle: '还没有登录日志',
    loginDesc: '有账号登录后，这里会出现记录',
    auditTitle: '还没有操作日志',
    auditDesc: '有人操作后台功能后，这里会出现记录',
    noResult: '没有找到符合条件的日志',
  },

  readonlyTip: '日志只能查看，不能修改、删除或导出',
} as const;
