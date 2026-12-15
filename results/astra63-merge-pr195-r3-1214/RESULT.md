# 业务与生态整合 PR #195 Astra 6.3 r3 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**审计 HEAD** `f560d66cbb57094a2cd75d4a2dbb3d0859e4cbc9`  
**基线** `1cc5b61883f19e34f36d747f74ca89bac4fd3075`

| 核验项 | 结果 |
|---|---|
| 迁移及禁区 | 通过。0001–0012 原样保留，双库各 48 组新增迁移及回退齐全，MySQL 16/16 新表显式 `utf8mb4_bin`，未触碰禁区。 |
| SandAI | 通过。保持内置核心能力，未发现伪造生产租约或 nanoid 主键。 |
| 插件唯一内核 | **阻断。** CLI 新增独立生命周期账本，与 PackageOps 网页链存在状态分歧。 |
| 主键规则 | **阻断。** 0013、0017、0042、0044 等未遵守增长表雪花主键要求。 |
| 安全与常驻内存 | 部分通过。文件签名下载拒绝机制有效；开放平台防护实现存在，但未发现生产装配。任务处理器存在失效连接缓存风险。 |
| 契约与门禁 | 双库契约摘要匹配，新增 8 个接口与生成物对应。PHPStan baseline 未扩大，测试完整性基线减少 12 条。 |
| CI 与冲突 | 元数据为 `MERGEABLE`，本地基线为候选祖先。CI 全绿未获证实。 |

**剩余阻断与修复项**

- **P1** `tools/package-ops:677–682,832–851` 与 `PackageOps.php:541–549` 分别维护生命周期状态。网页卸载后，CLI 可能仍判定已安装。
- **P1** `0013_create_upload_task.sql:6` 使用数据库自增，`0017_create_upload_chunk.sql:12` 使用联合主键，两库均违反明确的雪花规则。新增宿主组织列亦与仓内单租户规范冲突。
- **P2** `DeferredTaskHandler.php:31–35` 永久缓存旧 PDO，数据库重连后文件清理任务可能持续失败。
- **P2** `contract/openapi.yaml:417` 缺少公开签名下载参数类型及取值约束。
- **验收缺口** GitHub 实时查询连接失败，平台审批返回 `Rejected("approval request failed")`，无法确认该 SHA 全部 CI 绿色。

**终审驳回。** 全程只读，未修改文件、执行迁移、提交或部署。

模型记录均为 openai，子任务请求与实际一致。

- 主 Agent：`gpt-6.3-astra / high`
- `astramedium__architecture`、`astramedium__files`、`astramedium__platform`、`astramedium__tasks`：`gpt-6-astra / medium`
- `solhigh__migrations`、`solhigh__contract`、`solhigh__checks`：`gpt-6.1-sol / high`
=== RUN COMPLETE ===
