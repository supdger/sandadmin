# 本机自动巡检审合最新快照

- 更新时间：2026-12-31 03:39:21 EST
- 本轮合入主干：无
- 本轮退回/未合：#255(Sol_reject)

## Sol 批次 (255)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #255 暂缓合入。** 已按实际 Git diff 和提交源码审查全部 153 个改动文件，确认 6 项 P1，未发现 P0。本地 `origin/main`（`c5e81994e6311fdb483008da80c05aa2d4bb4dd8`）是 PR 头（`c3fab39cfb5c83fc895cb2841cfbdce8e3eab452`）的祖先，可无冲突快进，`git diff --check` 通过。阻断依据为以下代码缺陷。

1. **P1 · 失败升级可撤销另一进程的升级状态。** 同一数据库和插件目录使用不同 `--work-dir` 会各自取锁。两个进程读取同一代次后，后者的 CAS 失败仍会触发回滚，并把前者写入的 `upgrading` 当成本次写入恢复。**最低验收：** 对同一目标使用不同工作目录并发升级，证明失败方无法恢复另一进程的账本，且成功方迁移期间插件始终不可执行。 [PackageLifecycleLock.php:33–41](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageLifecycleLock.php#L33-L41) · [PackageExecutor.php:788–836](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L788-L836) · [PackageJournal.php:494–502](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageJournal.php#L494-L502)

2. **P1 · 首装插件可在迁移完成前启动。** 新目录先进入运行根，迁移完成后才首次登记。开发构建会放行有清单但无登记的目录，迁移期间或中断后启动宿主可拉起半安装插件的自定义进程。**最低验收：** 在落位后、迁移提交前暂停及中断首装，分别启动宿主，确认插件进程和启动项均被拦截，完成显式启用后才执行。 [PackageExecutor.php:805–824](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L805-L824) · [PluginActivation.php:332–342](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Bootstrap/PluginActivation.php#L332-L342) · [KernelApp.php:216–242](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Bootstrap/KernelApp.php#L216-L242)

3. **P1 · 前滚恢复可执行与原验包内容不同的 SQL。** 恢复只核对 `manifest.json` 摘要，随后重新从运行目录读取 SQL 和结构清单。尚未应用的 SQL 与对应结构清单一同变化时，原发行包完整性与对象归属校验均未重建。**最低验收：** 将恢复所用 SQL 和结构清单绑定到原验包材料。部分迁移提交后，单独或同时替换这两类文件，恢复均须在发送 SQL 前拒绝并保留日志。 [PackageExecutor.php:509–520](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L509-L520) · [DbalMigrationExecutor.php:64–68](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/DbalMigrationExecutor.php#L64-L68)

4. **P1 · 首装在数据库恢复后可被错误结案。** 首装写入 `committed` 后若进程中断，原库再恢复到迁移前恢复点，注册行和迁移记录会消失。`recover` 仍进入已提交分支，单凭插件目录存在就可清除日志，留下新版文件与旧库。**最低验收：** 双库覆盖该中断和恢复点场景。仅在文件、注册行和迁移账本一致时结案，否则保留日志并报失败。 [PackageExecutor.php:433–444](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageExecutor.php#L433-L444) · [PackageJournal.php:290–308](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageJournal.php#L290-L308) · [PackageJournal.php:322–339](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageJournal.php#L322-L339)

5. **P1 · PostgreSQL DDL 表达式可修改非插件序列。** 准入按 `ALTER TABLE` 动作开头放行，未约束默认值和约束表达式的副作用。迁移连接具备目标序列权限时，表达式可改变宿主或其他插件的序列值，事务回滚也无法撤销该变化。**最低验收：** 对允许的表达式和对象引用做完整校验，拒绝未获准的副作用调用，并验证失败迁移不改变非插件序列状态。 [PackageMigrationSql.php:290–324](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageMigrationSql.php#L290-L324) · [MigrationRunner.php:744–750](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php#L744-L750) · [PostgreSQL 序列函数文档](https://www.postgresql.org/docs/15/functions-sequence.html)

6. **P1 · DDL 对象归属校验遗漏索引所属表和 MySQL 底层表。** PostgreSQL `DROP INDEX` 接受包自报登记及名称包含前缀的索引，未确认实际所属表。MySQL `CREATE TABLE` 只核对新表名，未检查 `MERGE` 表选项引用的底层 MyISAM 表可跨库。**最低验收：** PostgreSQL 在执行前核对索引所属表，MySQL 拒绝未授权的底层表引用，两库回归均证明宿主及其他插件对象不受影响。 [PackageMigrationSql.php:178–190](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageMigrationSql.php#L178-L190) · [PackageMigrationSql.php:229–250](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageMigrationSql.php#L229-L250) · [PackageMigrationSql.php:365–381](https://github.com/supdger/sandadmin/blob/c3fab39/server/plugin/sandadmin/src/Module/Package/PackageMigrationSql.php#L365-L381) · [PostgreSQL DROP INDEX](https://www.postgresql.org/docs/15/sql-dropindex.html) · [MySQL MERGE 存储引擎](https://dev.mysql.com/doc/refman/8.4/en/merge-storage-engine.html)

权限、sudo、可信网段、归档验签、双库账本及连接 schema 已纳入核验，未发现其他已证实的 P0/P1。审查全程只读，未修改 `./repo`，未运行数据库回归或执行合并。GitHub 实时查询因网络受限且权限申请未通过，CI 全绿沿用你提供的状态。

主 Agent 实际记录为 `gpt-6.2-sol / high / openai`。子任务 `gpt61solhigh__lifecycle`、`gpt61solhigh__migration`、`gpt61solhigh__packageguard`、`gpt61solhigh__entrypoints` 均请求 `gpt-6.1-sol / high`，实际记录均为 `gpt-6.1-sol / high / openai`。

=== RUN COMPLETE ===
