// /system/update 与 /system/plugins 是同一个生产查看页，页面文案在 plugins
// 命名空间；这里只留路由面包屑兜底用的 title（路由模块引用 systemUpdate:title）。
export default {
  title: '插件与系统版本',
} as const;
