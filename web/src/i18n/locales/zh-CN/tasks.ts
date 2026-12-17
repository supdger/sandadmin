export default {
  title: '任务中心',
  subtitle: '后台任务和定时任务的执行进度、结果与记录',

  sections: {
    runs: '后台任务',
    schedules: '定时任务',
  },

  search: {
    typePlaceholder: '按任务类型搜索',
    stateAll: '全部状态',
    mineOnly: '只看我发起的',
  },

  states: {
    queued: '排队中',
    running: '执行中',
    succeeded: '已完成',
    failed: '失败',
    cancelled: '已取消',
  },

  columns: {
    type: '类型',
    state: '状态',
    progress: '进度',
    stage: '阶段',
    createTime: '发起时间',
    finishTime: '完成时间',
    error: '错误信息',
    actions: '操作',
  },

  actions: {
    refresh: '刷新',
    detail: '详情',
    download: '下载结果',
    downloaded: '已开始下载',
    downloadFailed: '结果文件没能下载，请稍后再试',
  },

  empty: '还没有任务',
  emptyDesc: '后台任务执行时会出现在这里',

  schedules: {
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
    actions: {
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
      finishTime: '结束时间',
      error: '失败原因',
      close: '关闭',
    },
  },

  detail: {
    title: '任务详情',
    id: '任务 ID',
    startTime: '开始时间',
    resultFile: '结果文件',
    error: '失败原因',
    download: '下载结果',
    downloading: '下载中',
  },
} as const;
