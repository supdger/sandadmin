export default {
  title: '插件与系统版本',
  subtitle: '查看当前系统版本与已安装插件运行状态',

  productionNotice: '这是生产环境，网页上不能安装、升级或停用插件。需要变动请联系负责部署的人。',
  upgradeGuideButton: '查看升级与新装插件说明',

  version: {
    cardTitle: '系统版本',
    currentLabel: '当前版本',
    latest: '已经是最新版本',
    updateAvailable: '有新版本 {{version}}，请联系负责部署的人升级',
  },

  list: {
    cardTitle: '已安装插件',
    columns: {
      name: '名称',
      purpose: '用途',
      version: '版本',
      requiresBase: '要求的底座版本',
      runState: '运行状态',
      actions: '操作',
    },
    runStates: {
      running: '正常运行',
      abnormal: '运行异常',
    },
    guide: '使用说明',
    empty: '还没有安装插件',
    emptyDesc: '需要安装插件时，请联系负责部署的人',
  },

  upgradeGuide: {
    title: '升级与新装插件说明',
    intro: '这个后台是生产环境，为了不出错，网页上不提供升级和安装的按钮。',
    upgradeTitle: '怎么升级系统或插件',
    upgradeSteps: '要升级时，告诉负责部署的人。他们会按部署流程在服务器上完成升级，完成后你刷新页面就能看到新版本。',
    installTitle: '怎么安装新插件',
    installSteps: '想要新功能时，先和负责部署的人说要加什么。由他们评估后在服务器上安装，装好会出现在这个列表里。',
    close: '关闭',
  },

  guideDrawer: {
    title: '使用说明',
    close: '关闭',
  },

  loadFailed: '版本和插件信息没能加载出来',
} as const;
