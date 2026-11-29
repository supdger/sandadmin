# RESULT — mysql-dialect-1129

## 结论

MySQL 8.4 方言、已批准迁移 0001–0007、迁移执行器、集成测试与插件安装/升级/卸载链路已补齐并在既有隔离实例上跑通。修复分支已推送，PR #138 保持 OPEN 且未合并；未发布、未出生产包。

## 模型与执行方式

- 实际使用模型是否为 `swe-2-1-high`：是（以 `model.txt`、CLI 配置与主代理运行时标识为准；精确数据库记录 caveat 见下）。
- `model.txt`：`swe-2-1-high`。
- `~/.config/devin/config.json` 的 `agent.model`：`swe-2-1-high`。
- 主代理运行时标识为 SWE-2.1 High；未使用 Fable、Fusion、Opus、Ultrafast，也未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。
- `sessions.db` 当前会话行的 `model` 字段为空，未记录更精确的 `generation_model`；按任务要求此项如实记为“数据库未记录”，未发现任何禁用模型使用证据。
- 子代理使用：本轮在修复 PR CI 的 TypePHP 可变调用失败时，使用过一次 CLI 内部 `dv-implementer` 子代理；其档案文件 `~/.config/devin/agents/dv-implementer.md` 明确 `model: swe-2-1-high`。除此之外未派其他子代理，未使用云端、Cursor 或 CloudAgent。任务文字同时包含“子代理也必须是 swe-2-1-high”和“不要另开下级会话”；这里如实披露该次工具内子代理使用。

## 基线与分支

- 开工时核到的 `origin/main`：`9f9312c0071e3a874f6343b14c20d0b70d7d4b8e`。
- 最终复核：`git merge-base origin/main HEAD` 仍为 `9f9312c0071e3a874f6343b14c20d0b70d7d4b8e`，即当时最新主线是当前分支祖先。
- 分支：`fix/mysql-dialect-1129`。
- 最终 HEAD / 远端分支 SHA：`0b00eb7c848aad03cd6b868b77dc0e9fb0d4876a`。
- 提交：
  1. `2ac9deb7683b0406475779cb9d656e5060d34435` — `feat: preserve mysql dialect implementation baseline`
  2. `4193d735c296a37f47e8dc352af431c2b5865924` — `fix: harden mysql runtime dialect handling`
  3. `0b00eb7c848aad03cd6b868b77dc0e9fb0d4876a` — `fix: make database env resolution statically analyzable`
- 差异范围：`origin/main...HEAD`，103 个文件，+7134 / -800；全部在 `server/` 内。`.github` / CI workflow 文件无差异。

## 修复单

- URL：https://github.com/supdger/sandadmin/pull/138
- state：`OPEN`
- mergedAt：`null`
- mergedBy：`null`
- base：`main`
- head：`fix/mysql-dialect-1129`
- head SHA：`0b00eb7c848aad03cd6b868b77dc0e9fb0d4876a`
- mergeStateStatus：`CLEAN`
- 最终检查状态：`dependency-audit`、`phpunit`、`phpstan`、`security-regression`、`postgres-integration-pg15`、`postgres-integration-pg17`、`快档：pre-merge --fast` 均为 `COMPLETED/SUCCESS`。push 与 pull_request 两组重复触发都成功。
- 曾失败并已修复：第一次 CI 的 `pre-merge --fast` 报 `server/config/database.php:31-35` 的 `$resolve()` 变量函数调用，TypePHP 无法静态确定。最终提交把闭包调用改成声明顺序遍历的静态结构，复跑 `php tools/typephp_check.php` 为 `FAIL=0 WARN=0 豁免=0`，CI 随后通过。未放宽豁免、未加 known_failure、未改 workflow。

## 做了什么

1. 新增 `server/database/migrations/mysql/0001_baseline_1_0_0.sql` 与 0002–0007 MySQL 8.4 等价迁移；0004–0007 带同名 `.down.sql`。不新建任务外业务表，不改已批准表结构。
2. 新增双库基础设施：`DatabaseUrlParser`、`DatabaseConfig`、`SqlDialect`、`SqlPlatform`、`MigrationDialect`、`SqlStatementSplitter`。
3. 迁移执行器支持 PostgreSQL / MySQL：MySQL 使用 `database/migrations/mysql`，命名锁按库名隔离，明确拒绝 MariaDB 和可识别版本低于 8.4 的 MySQL；ledger、up/down、恢复点与半成品失败文案按方言处理。
4. 仓储与服务层改为方言感知：标识符引用、upsert、insert-returning、时间/布尔绑定、LIKE 转义、JSON/UUID cast、interval、分页参数、审计布尔值、通知/组织/字典/文件/任务/幂等/限流等 SQL。
5. `server/config/database.php` 支持 `DB_TYPE` MySQL 归一化与 MySQL charset/collation，同时保持未安装/已安装缺变量的既有行为；最终版消除了 TypePHP 可变调用。
6. 集成测试从 PostgreSQL-only 假设改成按 `SAND_TEST_DB_URL` scheme 支持双库；测试引导挂载雪花发号器以匹配 MySQL bigint 主键口径。
7. 插件包链路补充数据库方言处理，`sand-hello` 夹具声明支持 `pgsql` 与 `mysql`，并用真实 MySQL 连接验证安装、升级、卸载与账本状态。

## 真实隔离库验证

口令只从 `~/agent-work/isolated-testdb-1129/secrets/` 下既有权限收紧文件读取；本文和证据文件均不记录口令。

### iso1129mysql 迁移

证据：`evidence/mysql-iso-status-before.log`、`evidence/mysql-iso-migrate-up.log`、`evidence/mysql-iso-schema-ledger.log`

| 命令（口令已脱敏） | 退出码 | 结果 |
| --- | ---: | --- |
| `SAND_TEST_DB_URL=<redacted mysql iso1129mysql> php bin/migrate.php status` | 0 | 起初账本为空，待执行 `host/0001` 到 `host/0007` |
| `SAND_TEST_DB_URL=<redacted mysql iso1129mysql> php bin/migrate.php up --recovery-point=iso1129mysql-pre-20261129` | 0 | 0001–0007 全部升级完成 |
| DBAL schema/ledger inspection | 0 | MySQL `8.4.13`，database=`iso1129mysql`，`table_count=38`，`ledger_rows=7` |

账本逐行：`host|0001..0007|up|applied`；0001 release `1.0.0`，0002–0007 release `1.1.0`。结构抽查：`metric_collected_time=1`、`metric_old_sample_time=0`、`announcement_level_len=16`、`dict_item_ref_table=1`、`schedule_suspend_time=1`。

### PostgreSQL/MySQL 结构形状对照

证据：`evidence/dual-schema-shape-final.log`

| 命令 | 退出码 | 结果 |
| --- | ---: | --- |
| information_schema table/column shape compare（口令脱敏） | 0 | `pg_tables=38`、`mysql_tables=38`、`missing_in_mysql=none`、`extra_in_mysql=none`、`column_diff_tables=none`、`dual_schema_shape=match` |

### 最终 HEAD 上复跑的测试

最终 HEAD 为 `0b00eb7c848aad03cd6b868b77dc0e9fb0d4876a`。证据在 `evidence/*postcommit.log`。

| 命令（口令已脱敏） | 退出码 | 结果 |
| --- | ---: | --- |
| `SAND_TEST_DB_URL=<redacted mysql iso1129mysql_scratch_1129a> vendor/bin/phpunit --testsuite integration` | 0 | `OK (221 tests, 1252 assertions)` |
| `SAND_TEST_DB_URL=<redacted pgsql iso1129pg> vendor/bin/phpunit --testsuite integration` | 0 | `OK (221 tests, 1247 assertions)` |
| `SAND_TEST_DB_URL=<redacted mysql iso1129mysql_scratch_1129a> php /tmp/mysql-plugin-lifecycle-final.php` | 0 | install 0.1.0 ok；upgrade 0.2.0 ok；uninstall ok；journal leftovers=0；验证行已清理 |
| `vendor/bin/phpunit --testsuite unit` | 0 | `OK (1177 tests, 8499 assertions)` |
| `vendor/bin/phpunit --testsuite contract` | 0 | `Tests: 257, Assertions: 645, Incomplete: 103`，退出码 0；Incomplete 为既有契约占位，不是失败 |
| `vendor/bin/phpstan analyse --memory-limit=1G` | 0 | `[OK] No errors` |
| `php tools/typephp_check.php` | 0 | `FAIL=0 WARN=0 豁免=0` |
| `php tests/http-error-data-test.php` | 0 | `ALL HTTP-ERROR-DATA ASSERTIONS PASSED` |
| `python3 tools/naming_check.py sql --allow naming-allow.txt server/database/migrations/mysql/*.sql` | 0 | 无 FAIL/WARN |
| `git diff -U0 origin/main -- server/src server/tests server/config \| python3 tools/naming_check.py code --allow naming-allow.txt --diff -` | 0 | 无 FAIL/WARN |
| `git diff -U0 origin/main -- server/src server/tests server/config \| python3 tools/naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff -` | 0 | 无 FAIL/WARN |
| `git diff -U0 origin/main -- server/src server/tests server/config \| python3 tools/naming_check.py notes --diff -` | 0 | 无 FAIL；有 WARN，见“卡点与说明” |

插件生命周期输出要点：`install_result=ok stage=done version=0.1.0`，账本 `state:installed`；`upgrade_result=ok stage=done version=0.2.0`，账本版本变为 0.2.0；`uninstall_result=ok`，账本 `state:uninstalled` 且 `uninstall_time` 存在；最后删除的只是本次验证创建的 `sand-hello` 账本行，复查 `sand_hello_rows_after_cleanup=0`。

### CI 最终状态

证据：`evidence/pr-138-final.jsonlog`

| 检查 | 状态 |
| --- | --- |
| dependency-audit（push / pull_request） | COMPLETED / SUCCESS |
| phpunit（push / pull_request） | COMPLETED / SUCCESS |
| phpstan（push / pull_request） | COMPLETED / SUCCESS |
| security-regression（push / pull_request） | COMPLETED / SUCCESS |
| postgres-integration-pg15（push / pull_request） | COMPLETED / SUCCESS |
| postgres-integration-pg17（push / pull_request） | COMPLETED / SUCCESS |
| 快档：pre-merge --fast（push / pull_request） | COMPLETED / SUCCESS |

## 数据库与仓库边界确认

- 是否碰现有业务库：否。
- 是否碰旧任务库：否。
- 是否清空过非本任务新建的库：否。
- 是否停/清两套隔离库：否；最终 `127.0.0.1:33306` 与 `127.0.0.1:25443` 端口仍可连通。
- 是否另建 MySQL 实例代替既有实例：否。集成测试使用的是既有 MySQL 8.4 隔离实例内的任务 scratch 库 `iso1129mysql_scratch_1129a`，不是新实例。
- 是否占用 5432、25540、25433、3306：否。
- 是否动 `/usr/local/mysql` 或本机原有 MySQL 数据目录：否。
- 是否修改 CI workflow：否；`git diff --name-only origin/main...HEAD -- .github` 为空。
- 是否合并 PR：否。
- 是否发布/出生产包：否。
- 是否强推、`reset --hard`、`--no-verify`、`git add -A`、`--admin`：否。
- 是否把隔离库口令写入仓库、RESULT、任务文件或可复制正文：否。

## 卡点与说明

1. PHPStan 默认 CLI 内存起初会因 PHP 进程 128M 限制崩溃，不是代码错误；最终按仓内大项目实际需要以 `vendor/bin/phpstan analyse --memory-limit=1G` 运行，退出码 0。
2. `naming_check.py notes` 对 `MigrationRunner.php` 报 WARN：把 diff 中新加的可执行代码行误判成“注释掉的代码”，并把紧邻 docblock 的说明长度算成 8 行。逐条核对后，`if ($native instanceof \PDO)`、`$native->exec(...)`、`return`、`throw` 等都是活代码，不是注释；未因此改代码。该检查退出码仍为 0，无 FAIL。
3. 复跑 MySQL 集成测试时第一次误把 scratch 库短写成 `scratch_1129a`，MySQL 正确拒绝访问；随后按既有授权库名 `iso1129mysql_scratch_1129a` 复跑通过。这是操作者库名误写，不是产品失败，最终证据以 postcommit 通过日志为准。
4. 契约套件仍有 103 个 Incomplete，和主线既有占位一致；退出码 0，不是本轮新增失败。
5. 当前 PR 只是未合并修复单，是否合入由技术总监验收决定；本轮未执行 merge。
