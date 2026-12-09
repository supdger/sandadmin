export default {
  permission: {
    denied: '你还没有权限查看这个区域',
  },

  org: {
    label: '组织',
    current: '当前组织',
    switcher: '切换组织',
    switched: '已切换到「{{name}}」，正在刷新数据和权限',
  },

  members: {
    routeTitle: '角色成员授权',
    title: '角色成员：{{name}}',
    subtitle: '把用户加入角色后，用户会获得这个角色已分配的权限。',
    columnUser: '姓名',
    columnAccount: '账号',
    columnDept: '部门',
    columnStatus: '状态',
    enabled: '启用',
    disabled: '停用',
    readonlyNotice: '成员变更接口目前只支持全量覆盖，缺少并发版本保护；为避免误恢复他人刚撤销的角色，本页暂时只读。',
    goPermissions: '配置权限',
    backRoles: '返回角色列表',
  },
} as const;
