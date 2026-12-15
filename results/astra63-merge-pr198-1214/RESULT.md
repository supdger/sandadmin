# 安全与多组织整合 PR #198 Astra 6.3 终审与审放结果

- 实际合入主干：无
- Astra 推荐：MERGE_ORDER: NONE
- Astra 退出码：0

---

MERGE_ORDER: NONE

**PR #198 终审驳回**

- HEAD：`e21509a4ef423e530ae6ee288a1cab5ad82be411`
- 基线：`1cc5b61883f19e34f36d747f74ca89bac4fd3075`
- CI：采信启动前全绿记录，`MERGEABLE` 已确认。

### 逐项核验

| 核验项 | 结论 |
|---|---|
| 封存迁移及数据库底座 | ✅ 0001–0012 原始 SQL 与基线完全一致 |
| 新增双库迁移 | ✅ 各 39 组，0013–0051 连续，同名回退齐全 |
| 旧项目及账号体系边界 | ✅ 未发现越界修改或 SandIAM 身份混用 |
| TLS / SSRF | ✅ 静态审查未发现明确绕过 |
| 组织隔离与数据范围 | ✅ 请求结束清理上下文，范围判定无共享请求态 |
| MFA / sudo | ⚠️ 恢复码仅授予 180 秒重绑窗口，但全局强制尚未启用 |
| 认证存储故障 | ✅ 已执行认证的存储异常路径拒绝放行 |
| 防篡改审计与出箱 | ❌ 首次投递存在一致性缺口 |
| OpenAPI / Schema | ✅ 24 份产物源哈希、198 条迁移摘要全部匹配 |
| PHPStan / 测试完整性 | ✅ 未新增 PHPStan baseline，未放宽测试完整性基线 |

### 剩余阻断

1. **高危操作门禁尚未全面强制。** `server/config/container.php:25,156,161` 明确设置 `$sessionGateEnabled=false`，`SudoMiddleware.php:65–66` 在无会话身份时放行下游。虽然属于计划中的分步启用，仍不能通过本次全局强制验收。
2. **审计出箱首次投递可能误确认。** `DbalAuditOutbox.php:115–133` 未核对出箱行 ID 与载荷事件 ID 的一致性，双库迁移 `0026` 也无对应约束。应补齐一致性校验及异常拒绝回归。

另需注意，审计链头与事件已同事务提交，但链核验及可信检查点尚无生产调用入口，契约明确将核验 CLI 留至后续运维任务。

本轮仅只读静态审计，未修改文件、执行迁移或重新运行测试。断网不计入驳回原因。

**模型记录**：主 Agent `gpt-6.3-astra / high / openai`。子任务 `astramedium__auth`、`astramedium__scope`、`astramedium__audit`、`astramedium__egress` 请求及实际均为 `gpt-6-astra / medium`；`solhigh__contract`、`solhigh__migration` 请求及实际均为 `gpt-6.1-sol / high`，provider 均为 `openai`。
=== RUN COMPLETE ===
