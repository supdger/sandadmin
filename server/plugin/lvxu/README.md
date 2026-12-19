# 律序（lvxu）插件

当前落地内容：

- 案件管理后端：`sand_lvxu_case` 双库迁移（PostgreSQL 15+/MySQL 8.4+）、分页筛选、新建、详情、更新、归档。
- 后台接口：插件契约命名空间为 `/api/admin/v1/plugin/lvxu/*`，包括 `cases` 与 `knowledge/documents`；权限码为 `lvxu:case:*`、`lvxu:knowledge:*`。
- 知识库闭环：法规条文和案卷文本经 SandAI 知识库统一入库切片，检索硬限定 `lvxu:statute` / `lvxu:case` 两个作用域。
- SandAI：`lvxu.case_assistant` 绑定 `lvxu_case_lookup`、`lvxu_deadline_check`、`lvxu_document_draft`、`knowledge_search`；工具仍走权限码、输入输出 Schema、审计与 `party_name` 脱敏。

说明：宿主插件迁移执行器尚未上线前，`migrations/` 是供内核统一执行器消费的声明式迁移序列，插件自身不带迁移执行器、不建私有台账。
