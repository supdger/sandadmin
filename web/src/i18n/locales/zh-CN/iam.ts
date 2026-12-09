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
    columnActions: '操作',
    enabled: '启用',
    disabled: '停用',
    addUser: '添加成员',
    add: '加入角色',
    added: '成员已加入角色',
    remove: '移除',
    removeTitle: '移除成员「{{name}}」？',
    removeBody: '移除后，这个用户不再拥有角色「{{role}}」的权限。',
    removed: '成员已移除',
    saveFailed: '成员授权保存失败，请重试',
    goPermissions: '配置权限',
    backRoles: '返回角色列表',
  },
} as const;
