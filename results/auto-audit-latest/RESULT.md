# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 13:35:36 EST
- 本轮合入主干：无
- 本轮退回/未合：#255(Sol_reject)

## Sol 批次 (255)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #255 — 暂缓合入。P1：恢复可能撤回已提交迁移对应的新版插件。**

- **MySQL 并发结案。** `server/plugin/sandadmin/src/Module/Package/DbalMigrationExecutor.php:81–94` 分两次读取已应用版本和开放意图，且未持有数据库迁移锁。若 `reconcile` 在两次读取之间提交（`server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php:1229–1258`），恢复会读到旧版本列表和已关闭的意图，随后回退插件文件，留下新版数据库结构。回退判定位于 `server/plugin/sandadmin/src/Module/Package/PackageExecutor.php:403–408`。
- **PostgreSQL 账本定位。** 同一恢复路径按连接的 `search_path` 查找账本，实际迁移则固定使用 `public`（`server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php:1593`）。搜索路径中存在更优先的同名账本时，新进程可能把已完成的迁移误判为未执行。

**最低验收**：恢复日志绑定实际数据库及 schema。恢复与迁移结案共用数据库锁，回退前读取一致的账本状态。目标不符或状态无法确认时，保留新版文件、备份和日志。双库回归至少覆盖 MySQL 并发结案和 PostgreSQL 同名账本场景。

本地 `origin/main`（`c5e81994`）可无冲突快进至 `pr-255`（`ccaa0f36`）。验签、解包和权限入口未发现其他 P0/P1。`git diff --check` 与 81 个 PHP 文件的语法检查通过。本轮未重跑双库测试，仓库未修改，未执行合入。

主 Agent 实录为 `gpt-6.2-sol / high / openai`。子 Agent `solhigh__package_trust`、`solhigh__package_lifecycle`、`solhigh__dual_db`、`solhigh__git_and_integration` 均请求 `gpt-6.1-sol / high`，实录均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
