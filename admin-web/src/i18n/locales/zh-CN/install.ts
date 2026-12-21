export default {
  title: '安装向导',
  intro: '填好数据库和管理员，几步就能装好',

  installed: {
    title: '系统已安装',
    description: '检测到系统已经装好了，正在带您去登录页。',
    goLogin: '去登录',
  },

  steps: {
    env: '环境检查',
    data: '填写信息',
    finish: '完成安装',
  },

  env: {
    checking: '正在检查运行环境…',
    ready: '环境都就绪了，可以继续。',
    retry: '重新检查',
    failed: '有环境项目没通过，请按提示处理后再继续。',
  },

  database: {
    title: '数据库',
    tip: '请先建好一个空数据库，再填它的连接信息。',
    type: '数据库类型',
    postgresql: 'PostgreSQL',
    mysql: 'MySQL',
    host: '数据库主机',
    port: '端口',
    name: '数据库名',
    user: '数据库账号',
    password: '数据库密码',
    hostPlaceholder: '比如 127.0.0.1',
    portPlaceholder: '比如 5432',
    namePlaceholder: '比如 sandadmin',
    userPlaceholder: '比如 sandadmin',
    passwordPlaceholder: '输入数据库密码',
    test: '测试连接',
    testing: '正在测试…',
    testOk: '连接成功：{{driver}} {{version}}',
    testNeeded: '请先测试连接，连接成功后再下一步。',
    invalid: '请先把数据库信息填完整。',
  },

  security: {
    title: '安全校验与站点地址',
    tip: '首次网页安装需要服务端生成的一次性令牌，并请确认后台正式访问地址。',
    token: '一次性安装令牌',
    tokenPlaceholder: '从启动终端或 server/runtime/setup.token 复制',
    tokenRule: '请填写服务端生成的一次性安装令牌',
    siteOrigin: '后台访问地址',
    siteOriginPlaceholder: '例如 https://admin.example.com',
    siteOriginRule: '请填写完整协议和域名（如 https://admin.example.com），不要带路径',
  },

  recovery: {
    title: '继续未完成的安装',
    description: '检测到已有环境配置但安装尚未完成，请填写服务端生成的一次性安装令牌以验证状态并继续完成安装。',
    submit: '验证令牌并继续',
  },

  tls: {
    cliOnlyTip: '如需为远程数据库配置自定义 TLS 证书路径，请使用命令行 php webman sand:install。',
  },

  admin: {
    title: '管理员',
    tip: '这是装好后的第一个登录账号。',
    username: '管理员账号',
    phone: '手机号',
    nickname: '姓名',
    password: '登录密码',
    confirmPassword: '确认密码',
    usernamePlaceholder: '4-20 位字母、数字或下划线',
    phonePlaceholder: '11 位手机号',
    nicknamePlaceholder: '比如 系统管理员',
    passwordPlaceholder: '至少 12 位，含字母和数字',
    confirmPasswordPlaceholder: '请再输入一次密码',
    required: '这一项必填',
    usernameRule: '管理员账号必须是 4-20 位字母、数字或下划线',
    phoneRule: '手机号必须是 11 位、以 1 开头',
    passwordRule: '密码至少 12 位，要同时有字母和数字',
    mismatch: '两次输入的密码不一样',
  },

  finish: {
    tip: '请确认信息，点击开始安装后请不要关闭页面。',
    database: '数据库',
    databaseType: '数据库类型',
    databaseHost: '数据库地址',
    databaseName: '数据库名',
    siteOrigin: '后台访问地址',
    adminUsername: '管理员账号',
    adminNickname: '管理员姓名',
    start: '开始安装',
    installing: '正在安装，请稍等…',
    successTitle: '安装完成',
    successDescription: '管理员账号已经建好，正在带您去登录页。',
    restartTitle: '安装完成，还需重启服务',
    restartDescription: '后台服务还没接管新配置，请重启后台服务后再登录。',
    restartedLogin: '我已重启，去登录',
    goLogin: '去登录',
    failed: '这次安装没成功',
    retry: '重新安装',
  },

  actions: {
    prev: '上一步',
    next: '下一步',
  },
} as const;
