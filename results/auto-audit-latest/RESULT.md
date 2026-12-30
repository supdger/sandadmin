# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 18:41:08 EST
- 本轮合入主干：无
- 本轮退回/未合：#255(Sol_reject)

## Sol 批次 (255)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #255 · P1 阻断：迁移未结案时，宿主可执行新版插件。** 升级先将新版放入运行目录，再执行数据库迁移和登记。宿主只检查清单是否存在及旧账本是否启用，因此开发宿主热重载或重启后，新版可在旧结构或部分迁移的结构上运行。迁移失败保留新版目录时，这个窗口会持续到恢复结案。[PackageExecutor.php:418–451](https://github.com/supdger/sandadmin/blob/d158731dfa4258871f48e3ac7bfacdf90906a450/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L418-L451) · [PackageExecutor.php:741–754](https://github.com/supdger/sandadmin/blob/d158731dfa4258871f48e3ac7bfacdf90906a450/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L741-L754) · [PluginActivation.php:332–342](https://github.com/supdger/sandadmin/blob/d158731dfa4258871f48e3ac7bfacdf90906a450/server/plugin/sandadmin/src/Bootstrap/PluginActivation.php#L332-L342)

**最低验收标准**：在 MySQL 8.4 和 PostgreSQL 上分别验证已启用插件的升级。在迁移等待或中断后，宿主启动、热重载、请求和后台任务均不得执行新版。迁移、账本和契约产物一致并结案后，才恢复原有启用状态。

已核对实际 diff 及最新源码。`origin/main`（`c5e81994`）是 PR 头（`d158731d`）的祖先，Git 层面可快进且无冲突。同一头提交的依赖审计、安全回归及双库集成 CI 均绿，源码审查未确认其他 P0/P1。本轮仅只读核验，工作树保持干净，未本地重跑集成测试，未合并或部署。[合并门禁](https://github.com/supdger/sandadmin/actions/runs/52859357024) · [依赖审计](https://github.com/supdger/sandadmin/actions/runs/52859357004)

主 Agent 实际为 `gpt-6.2-sol / high / openai`。子任务 `solhigh__archive_and_trust`、`solhigh__migration_dual_db`、`solhigh__lifecycle_recovery`、`solhigh__merge_and_contracts` 的请求配置均为 `gpt-6.1-sol / high`，实际记录均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
