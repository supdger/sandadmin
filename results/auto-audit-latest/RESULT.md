# 本机自动巡检审合最新快照

- 更新时间：2026-12-29 23:34:30 EST
- 本轮合入主干：无
- 本轮退回/未合：#258(Sol_reject)

## Sol 批次 (258)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #258 未通过。** 基于候选 `4594bee6` 的实际 Git diff 和提交源码审查，相对本地 `origin/main` `92703ace` 的只读三方检查未发现合并冲突。确认两项 P1。

1. **随包插件迁移会阻断宿主升级和首装重试。** 首装将插件迁移写入共享账本，宿主迁移命令仍只加载 `host` 目录。内存复核确认，账本含已应用的插件迁移时，一致性检查会以找不到迁移文件为由拒绝继续。最低验收要求在 MySQL 8.4 和 PostgreSQL 实库验证两条路径：随包首装成功后可执行标准宿主升级，插件迁移提交后、创建管理员前中断也能重试完成。全程保留账本校验，已应用的 DDL 不重复执行。 [SetupService.php:289](/Users/supdger/agent-work/assistant/auto-audit-work/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php:289) · [MigrationCommand.php:97](/Users/supdger/agent-work/assistant/auto-audit-work/repo/server/plugin/sandadmin/src/Infra/Migration/MigrationCommand.php:97) · [LedgerConsistency.php:43](/Users/supdger/agent-work/assistant/auto-audit-work/repo/server/plugin/sandadmin/src/Infra/Migration/LedgerConsistency.php:43)
2. **多插件首装部分入账后，服务重启会阻断安装恢复。** 插件逐个提交安装记录。首条提交后、安装锁落盘前中断，启动守卫会把部分账本当作完整集合，与签名清单严格比对，导致 Webman Worker 拒启。内存复核确认部分集合会被拒绝。最低验收要求在双库分别用至少两个随包插件，在首条入账后注入中断。完整重启后须能继续安装、完成全部入账并落锁，落锁后仍严格校验完整集合。 [SetupService.php:310](/Users/supdger/agent-work/assistant/auto-audit-work/repo/server/plugin/sandadmin/src/Module/Setup/SetupService.php:310) · [ContractIntegrityGuard.php:145](/Users/supdger/agent-work/assistant/auto-audit-work/repo/server/plugin/sandadmin/src/Bootstrap/ContractIntegrityGuard.php:145) · [AssemblyManifest.php:596](/Users/supdger/agent-work/assistant/auto-audit-work/repo/server/plugin/sandadmin/src/Contract/Build/AssemblyManifest.php:596)

`./repo` 未修改。未重跑双库集成测试，未执行合并或部署。

模型记录：主 Agent 为 `gpt-6.2-sol / high / openai`。子任务 `solhigh__assembly_integrity` 和 `solhigh__setup_release` 均请求 `gpt-6.1-sol / high`，实际均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
