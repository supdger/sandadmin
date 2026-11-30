export default {
  title: '服务监控',
  subtitle: '看机器和服务跑得怎么样，这里只能查看，不能在网页上处理',
  refresh: '刷新',
  loadFailed: '服务状态没能加载出来',
  retry: '重新加载',
  empty: '暂时没有可查看的服务状态',
  emptyDesc: '等服务接入监控后，这里会显示各项运行状态',
  suggestionLabel: '处理建议',
  checkedAt: '检查时间：{{time}}',
  states: {
    normal: '正常',
    warning: '需要注意',
    danger: '异常',
  },
  services: {
    database: '数据库连接',
    cache: '缓存服务',
    queue: '后台队列',
    storage: '文件存储空间',
  },
} as const;
