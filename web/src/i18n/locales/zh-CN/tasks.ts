export default {
  title: '定时任务',
  subtitle: '系统定时做的事，这里只能看，不能在网页上开关',

  columns: {
    name: '名称',
    schedule: '执行周期',
    lastResult: '上次结果',
    status: '当前状态',
    actions: '操作',
  },

  statusLabels: {
    enabled: '启用中',
    disabled: '已停用',
  },

  lastResult: {
    succeeded: '成功',
    failed: '上次执行失败',
    none: '还没运行过',
  },

  states: {
    queued: '排队中',
    running: '执行中',
    succeeded: '已完成',
    failed: '失败',
    cancelled: '已取消',
  },

  actions: {
    refresh: '刷新',
    runs: '执行记录',
  },

  empty: '还没有定时任务',
  emptyDesc: '系统或插件登记定时任务后会出现在这里',

  runs: {
    title: '执行记录',
    empty: '还没有执行记录',
    emptyDesc: '这个任务运行之后会在这里留下记录',
    schedule: '执行周期',
    status: '当前状态',
    source: '来源',
    nextRunTime: '下次执行',
    startTime: '开始时间',
    finishTime: '结束时间',
    error: '失败原因',
    close: '关闭',
  },
} as const;
