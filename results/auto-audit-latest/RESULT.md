# 本机自动巡检审合最新快照

- 更新时间：2026-12-30 23:51:28 EST
- 本轮合入主干：无
- 本轮退回/未合：#253(Sol_reject)

## Sol 批次 (253)
- 审定顺序：MERGE_ORDER: NONE

MERGE_ORDER: NONE

**PR #253 不通过，确认 3 项 P1。** 已审查实际 Git 差异及头提交 `5e0ff67d` 的源码。`origin/main` 的 `c5e81994` 是该提交的祖先，当前无合并冲突。GitHub 的 PostgreSQL 15/17、MySQL 8.4 和安全门禁均通过。 [PR #253](https://github.com/supdger/sandadmin/pull/253) · [CI 结果](https://github.com/supdger/sandadmin/actions/runs/52828844485)

1. **P1｜MySQL 旧账本接管中断后无法结案。** `ALTER TABLE` 提交后，如果进程在退役历史行回填完成前中断，`reconcile` 会先因空 `filename` 拒绝账本，无法进入修复分支。开放意图随即阻止后续迁移。现有测试的辅助函数执行了全部回填。**最低验收**是在 MySQL 8.4 上覆盖首次回填前和部分回填后的中断点，验证 `reconcile` 能依据原计划补齐元数据、保留历史字段、结案并继续升级，无需重放业务 SQL。 [MigrationLedger.php:214](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/src/Infra/Migration/MigrationLedger.php#L214) · [MigrationRunner.php:518](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php#L518) · [现有测试:471](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/tests/Integration/Infra/Migration/MultiNamespaceMigrationTest.php#L471) · [MySQL 隐式提交规则](https://dev.mysql.com/doc/refman/8.4/en/implicit-commit.html)
2. **P1｜插件索引的 SQL 权限校验漏掉实际目标表。** `CREATE INDEX` 校验只读取 `ON` 后的首个标识符，丢弃后续限定名。数据库会按完整名称解析目标。如果迁移账号拥有额外权限，语句可改动目标 schema 之外的结构，而当前 schema 的快照无法发现该变化。**最低验收**是在业务 SQL 发出前按两种方言完整解析目标，并拒绝越界或无法完整解析的标识符。双库回归须同时证明合法索引可创建、越界语句在执行前被拒绝。 [PluginMigrationSqlValidator.php:103–117](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/src/Infra/Migration/PluginMigrationSqlValidator.php#L103-L117) · [MigrationRunner.php:2609](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php#L2609) · [PostgreSQL `CREATE INDEX`](https://www.postgresql.org/docs/15/sql-createindex.html)
3. **P1｜插件独立库的首次迁移无法走通。** 正式 CLI 强制插件使用已登记连接，但它直接加载的发行版配置只登记宿主 `default`。即便补上插件连接，执行器仍要求目标库或 schema 已有宿主对象所有权表，而该表只随宿主迁移创建。现有集成测试复用了带登记表的同库连接。**最低验收**是通过正式 CLI，在 PostgreSQL 和 MySQL 的独立目标上使用受限插件账号完成首次迁移、对象登记和无操作重跑，并验证宿主或其他插件的连接会被拒绝。 [MigrationCommand.php:69–82](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/src/Infra/Migration/MigrationCommand.php#L69-L82) · [database.php:232–282](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/config/database.php#L232-L282) · [MigrationRunner.php:2341–2360](https://github.com/supdger/sandadmin/blob/5e0ff67d/server/plugin/sandadmin/src/Infra/Migration/MigrationRunner.php#L2341-L2360)

本轮只读核验。差异检查和 26 个变更 PHP 文件的语法检查通过。仓库无改动，未执行迁移、合并或部署。

模型实测为 `gpt-6.2-sol / high / openai`。子任务 `migration_ownership_review` 和 `dual_db_consistency_review` 均请求继承父 Agent，实测配置相同。

=== RUN COMPLETE ===
