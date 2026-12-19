export default {
  title: 'AI 知识库',
  subtitle: '查看知识库集合，并直接调试法规、案卷等业务资料的检索效果',

  actions: {
    refresh: '刷新',
  },

  collections: {
    title: '知识库集合',
    filters: {
      scopeAll: '全部作用域',
      keywordPlaceholder: '搜索名称、作用域或引擎',
    },
    columns: {
      title: '集合',
      scope: '作用域',
      engine: '检索引擎',
      status: '状态',
      documentCount: '文档数',
      chunkCount: '切片数',
      actions: '操作',
    },
    status: {
      enabled: '启用',
      disabled: '停用',
    },
    actions: {
      debug: '检索调试',
    },
    empty: '还没有知识库集合',
    emptyDesc: '律序法规库、案卷库等业务插件登记知识库后，会在这里显示。',
    emptyFiltered: '没有找到匹配的集合',
    emptyFilteredDesc: '请换一个作用域或关键词再试。',
  },

  searchPanel: {
    title: '在线检索调试台',
    description: '选择作用域并输入查询词，立即查看命中的切片、相关度和来源。',
    noPermission: '当前账号没有知识库检索权限，只能查看集合列表。',
    fields: {
      scope: '作用域',
      scopePlaceholder: '请选择作用域',
      query: '查询词',
      queryPlaceholder: '例如：劳动合同解除',
      limit: '返回条数',
      filters: '元数据过滤（JSON，可留空）',
      filtersPlaceholder: '{"law_level":"national","effective":true}',
    },
    filtersHelp: '键名用小写字母、数字和下划线；值只支持文字、数字和布尔值。',
    actions: {
      search: '开始检索',
    },
    errors: {
      scopeRequired: '请先选择作用域',
      queryRequired: '请输入查询词',
      filtersInvalid: '元数据过滤不是有效的 JSON 对象，或含有不支持的键和值',
      searchFailed: '检索没有完成，请稍后再试',
    },
    columns: {
      index: '序号',
      title: '切片标题',
      score: '相关度',
      sourceUri: '来源路径',
      snippet: '正文片段',
    },
    initial: '还没有检索结果',
    initialDesc: '选好作用域并输入查询词后，点击“开始检索”。',
    empty: '没有命中内容',
    emptyDesc: '可以换个查询词、增加返回条数，或放宽元数据过滤。',
  },
} as const;
