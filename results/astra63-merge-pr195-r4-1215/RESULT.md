# 业务与生态整合 PR #195 Astra 6.3 r3 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**PR #195 终审驳回**  
HEAD `645efa2370d5e214955a986e938a25e3a60f78e3`  
基线 `1cc5b61883f19e34f36d747f74ca89bac4fd3075`

| 核验项 | 结论 | 证据 |
|---|---|---|
| 迁移红线 | ✅ 通过 | 0001–0012 未变；双库各 48 组新增迁移及回退连续完整；MySQL 16/16 新表显式 `utf8mb4_bin` |
| 业务边界 | ✅ 通过 | 未触碰旧 sand-package、pet_retail、进销存 |
| 核心架构 | ✅ 通过 | SandAI 内置于 Module/Ai；插件登记统一委托 PackageOps |
| 主键规则 | ❌ 未通过 | 四张 AI 表未使用 `id` 主键；0041、0056 使用 bigint 自增。未发现伪造生产租约或 nanoid 主键 |
| 常驻内存与文件 | ✅ 静态通过 | 未发现请求态跨组织泄漏；当前单组织装配、分片上传及公开签名下载具备拒绝保护 |
| 开放平台 | ⚠️ 有缺陷 | API 验签、防重放及 SSRF 防护具备；Webhook 存在过期租约重复投递风险 |
| 异步与调度 | ❌ 未通过 | 异步任务具备令牌及死信保护；长耗时调度存在重复执行风险 |
| 契约 | ❌ 未通过 | 双库快照及迁移哈希一致，113/113 路由匹配，但存在接口错误码遗漏 |
| 静态门禁 | ⚠️ 有例外 | PHPStan baseline 未放宽，测试完整性基线 29→17；新增 RawSqlRule 整文件豁免 |
| CI 与冲突 | ⚠️ 未证实 | 本地基线可直接合入，元数据为 MERGEABLE；缺少当前 HEAD 全绿证据 |

**剩余阻断**

1. **P1 调度租约** — `ScheduleEngine.php:60,92,114` 未提供续租，执行超过默认 300 秒后，成功结果仍可能被拒绝并再次执行。
2. **P2 Webhook** — `WebhookDeliveryEngine.php:36–48` 默认 100 条串行投递共用 60 秒租约，发送前未重新确认持有权。
3. **主键规范** — 迁移 `0029/0031/0032/0033/0041/0056` 需修正或提供明确例外依据。
4. **接口契约** — `openapi.yaml:626–633` 漏声明批量已读的 `NOT_FOUND`；新增文件接口部分拒绝响应返回空 `message`。
5. **门禁证据** — `RawSqlRule.php:100` 新增调度仓储豁免需复核。GitHub CLI 联网失败，提权申请返回 `Rejected("approval request failed")`，无法确认 CI 全绿。

本轮仅只读审计，未修改文件、运行项目测试、提交或部署。

**模型记录**（请求配置与实际记录一致，provider 均为 openai）

- 主 Agent：实际 `gpt-6.3-astra / high`
- `solhigh__schema`、`solhigh__core`、`solhigh__contract`、`solhigh__gates`：各 `gpt-6.1-sol / high`
- `astramedium__files`、`astramedium__open`、`astramedium__jobs`：各 `gpt-6-astra / medium`
=== RUN COMPLETE ===
