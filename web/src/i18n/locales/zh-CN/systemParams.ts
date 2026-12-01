export default {
  title: '参数配置',
  subtitle: '调整不影响登录安全的普通系统参数，保存后刷新仍会保留',
  save: '保存当前参数',
  saving: '保存中…',
  saved: '普通参数已保存',
  saveFailed: '参数保存失败，请稍后再试',
  loadFailed: '参数没能加载出来',
  retry: '重新加载',
  empty: '还没有可配置的普通参数',
  emptyDesc: '登录与密码策略、安全日志留存期属于安全设置，本批不在这里保存',
  securityNotice: '登录与密码策略、安全日志留存期属于安全设置，本批不在这里保存。',
  unsavedHint: '有改动还没保存',
  groups: {
    display: {
      title: '显示名称',
      description: '这些名称会出现在浏览器标题和后台左上角。',
    },
    list: {
      title: '列表与工作台',
      description: '控制工作台提示和普通列表默认分页，保存后本批列表立即按新条数显示。',
    },
  },
  valueRequired: '这一项需要填写',
  numberRange: '请输入 {{min}} 到 {{max}} 之间的数字',
} as const;
