# 律序（lvxu）最小插件骨架

当前只落地 SandAI 首步接入：`lvxu.case_assistant` 领域 Agent、`lvxu_case_lookup` 只读工具，以及民法典示例知识库初始化服务。

本插件没有自定义后台 HTTP 接口；Agent 列表、对话与知识库检索统一走宿主 `/api/admin/v1/ai/*` 契约。`contract/openapi.yaml` 只登记角色可授予的 `lvxu:case:index` 与 `lvxu:assistant:chat` 权限。案卷查询目前是插件内示例数据服务，用于验证 SandAI 的权限、Schema、脱敏与审计链路，后续再接真实案卷存储。
