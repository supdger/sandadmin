# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 12:09:07 EST
- 本轮合入主干：无
- 本轮退回/未合：#264(Sol_reject)

## Sol 批次 (264)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #264 · 不放行。** 已审查 `24d0e75` 相对本地 `origin/main` `b4b2911` 的实际差异。`origin/main` 是 PR 头提交的祖先，可快进、无合并冲突。以下四项 P1 阻断合入。

1. **历史插件升级后无法停用、升级或卸载。** `server/plugin/sandadmin/src/Module/Package/PluginState.php:35` 将旧值 `installed` 读作 `Enabled`，但同目录 `DbalPluginRegistry.php:265`、`:291` 用 `state = 'enabled'` 匹配仍为 `installed` 的数据库行，返回 `STALE_VERSION`。**最低验收**：PostgreSQL 和 MySQL 各保留一条旧版 `installed` 记录完成升级，验证停用、升级和卸载成功，过期的并发更新仍被拒绝。
2. **MySQL 恢复可能误报成功并遗留数据库对象。** `server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php:777` 执行 DDL，直至 `:818` 才写入已应用账本。若进程在两者之间退出，`Module/Package/RunnerMigrationPort.php:239` 和 `Module/Package/PackageExecutor.php:1210` 只凭账本无记录就允许回滚文件，可能删掉新包及恢复日志，留下已提交的 DDL。**最低验收**：在真实 MySQL 的该窗口中断进程，恢复须保留包和日志、返回 `recovery_required`，核对未结迁移与实际库结构后才可结案。[MySQL 8.4 官方文档](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)
3. **升级中断可能删除唯一的旧版备份。** `Module/Package/PackageExecutor.php:1541` 先移动新目录，`:1547` 才记录 `placed`。若中途退出，`Module/Package/PackageJournal.php:352` 跳过回滚，执行器在 `:1261` 恢复旧运行态，又在 `:1308` 将旧版备份当作孤儿清理。**最低验收**：在目录移动后、日志落盘前中断，恢复须还原并核对旧版目录与账本，或保留备份并明确报待恢复。
4. **失租的旧执行器仍能移走插件目录。** `Module/Package/PackageExecutor.php:880` 记录备份路径，`:881` 移动目录，`:885` 才复核租约。新执行器若已接管并恢复插件，旧执行器仍能继续移动目录，导致账本指向缺失的插件。**最低验收**：让接管发生在记录路径与移动目录之间，验证旧执行器恢复运行后无法移动、删除或回滚共享目录。

只读 `git diff --check` 和 73 个变更 PHP 文件的语法检查通过。双库集成与故障注入测试未在本轮重跑，仓库未修改，未执行合并。

主 Agent 实测 `gpt-6.2-sol / high / openai`。子任务 `solhigh__lifecycle_auth_fencing`、`solhigh__dual_db_recovery` 均请求 `gpt-6.1-sol / high`，实测均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
