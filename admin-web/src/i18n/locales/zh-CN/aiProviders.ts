export default {
  title: 'AI 服务商',
  subtitle: '连接 OpenAI 兼容服务和 Anthropic，SandAI 会用这里的默认模型工作',

  drivers: {
    openai: 'OpenAI 兼容',
    anthropic: 'Anthropic',
  },

  status: {
    enabled: '已启用',
    disabled: '已停用',
  },

  summary: {
    defaultModel: '默认模型',
    none: '还没有',
    noneHint: '先添加一个可用的服务商',
    available: '可用服务商',
    availableCount: '{{enabled}} / {{total}} 个',
    availableHint: '已启用 / 全部',
    probe: '最近探测',
    probeTested: '已测 {{count}} 个',
    probeHint: '点「测试连接」看真实延迟和失败原因',
  },

  table: {
    name: '名称',
    driver: '类型',
    endpoint: '服务地址',
    model: '模型',
    apiKey: 'API Key',
    settings: '限额与超时',
    status: '状态',
    probe: '最近探测',
    actions: '操作',
    default: '默认',
    keyMasked: '•••• {{last4}}',
    keyMissing: '未配置',
  },

  settings: {
    default: '默认',
    timeoutSeconds: '{{count}} 秒',
    value: '{{maxTokens}} tokens / {{timeout}}',
  },

  actions: {
    add: '添加服务商',
    addFirst: '添加第一个服务商',
    refresh: '刷新',
    test: '测试连接',
    edit: '编辑',
    setDefault: '设为默认',
    enable: '启用',
    disable: '停用',
    delete: '删除',
    thinkAgain: '再想想',
  },

  form: {
    addTitle: '添加 AI 服务商',
    editTitle: '编辑 AI 服务商',
    create: '添加',
    save: '保存',
    name: '名称',
    namePlaceholder: '例如：DeepSeek、OpenRouter、Claude',
    nameRequired: '请填写名称',
    driver: '服务类型',
    driverRequired: '请选择服务类型',
    endpoint: '服务地址',
    endpointPlaceholder: 'https://api.deepseek.com 或 https://api.anthropic.com',
    endpointHint: 'OpenAI 兼容服务可以填根地址，也可以填到 /v1',
    endpointRequired: '请填写服务地址',
    model: '默认模型',
    modelPlaceholder: '例如：deepseek-chat、gpt-4o-mini、claude-sonnet',
    modelRequired: '请填写模型名称',
    apiKey: 'API Key',
    apiKeyPlaceholder: '只保存在服务器加密存储里',
    apiKeyEditPlaceholder: '留空就不改原来的 Key',
    apiKeyHint: '这里不会保存明文，提交后也只看得到末四位',
    apiKeyEditHint: '已保存，末四位 {{last4}}；留空表示不修改',
    apiKeyRequired: '请填写 API Key',
    maxTokens: '最大 Token',
    maxTokensPlaceholder: '不填用服务默认',
    timeout: '超时时间（毫秒）',
    timeoutPlaceholder: '例如 30000',
    enabled: '启用',
    isDefault: '设为默认',
    securityHint: 'API Key 只会在这次提交时发送给服务器，不会存在浏览器里。',
  },

  probe: {
    none: '还没测试',
    ok: '连接成功',
    bad: '连接失败',
    latency: '{{latency}} 毫秒',
    success: '连接成功，延迟 {{latency}} 毫秒',
    failed: '连接失败：{{message}}（{{latency}} 毫秒）',
    failedGeneric: '没能完成测试，请稍后再试',
  },

  empty: {
    title: '还没有 AI 服务商',
    description: '先添加一个服务商，SandAI 才能开始工作',
  },

  emptyEnabled: {
    notice: '现在没有能用的 AI 服务商，SandAI 暂时不能用',
    action: '马上去添加',
  },

  confirm: {
    disableTitle: '停用「{{name}}」？',
    disableContent: '停用后 SandAI 不会再使用这个服务商，随时可以再启用。',
    enableTitle: '启用「{{name}}」？',
    enableContent: '启用后 SandAI 可以使用这个服务商。',
    defaultTitle: '把「{{name}}」设为默认？',
    defaultContent: '之后 SandAI 会优先使用模型 {{model}}。',
    deleteTitle: '删除「{{name}}」？',
    deleteContent: '删除后不能恢复，SandAI 也不能再使用这个服务商。',
  },

  toast: {
    added: '已添加「{{name}}」',
    saved: '已保存「{{name}}」',
    enabled: '已启用「{{name}}」',
    disabled: '已停用「{{name}}」',
    defaultSaved: '已把「{{name}}」设为默认',
    deleted: '已删除「{{name}}」',
    saveFailed: '保存失败，请稍后再试',
    deleteFailed: '删除失败，请稍后再试',
  },
} as const;
