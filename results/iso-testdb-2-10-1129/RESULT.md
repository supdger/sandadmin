# iso-testdb-2-10-1129 RESULT（隔离测试库 + Integration / 插件装升卸 / HR1-c 验收结果）

日期：2026-11-29（本机）
任务：iso-testdb-2-10-1129（专用隔离测试库 + Integration / 插件装升卸 / 账本验收准备）
基线 main 完整 SHA：`18a97d9a8fa8d01c644be810a8cf7bd67048b7f4`
工作树：`/Users/supdger/agent-work/assistant/iso-testdb-2-10-1129/worktree`
口令处理：本报告不写任何口令；命令记录统一以 `<PASSWORD>` 占位。口令只存于 `/Users/supdger/agent-work/isolated-testdb-1129/secrets/` 下 chmod 600 文件（`postgresql_iso1129_pg_rw.password`、`mysql_iso1129_mysql_rw.password`、`mysql_root.password`），未写入仓库、日志正文或本报告。

## 1. 实际模型记录

- 本任务 `model.txt` 指定：`swe-2-1-high`。
- 本机 `~/.local/share/devin/cli/sessions.db` 中，本任务 session `petal-plant` 的 assistant `generation_model` 只有 `swe-2-1-high`（另有 3 条 internal compactor 行，属内部压缩进程，不是执行代理）。
- 主代理与派出的 dv-* 子代理（dv-scout / dv-implementer / dv-implementer-sonnet / dv-executor / dv-verifier-swe）均按 `swe-2-1-high` 档案执行。
- 注意：另一个并行独立任务 `summer-weather` 会话中的 Fable 记录属于该任务，**不计入**本任务。

## 2. 隔离数据库实例（两套均仍在运行）

### PostgreSQL 18.4

- 实例目录：`/Users/supdger/agent-work/isolated-testdb-1129/postgresql/`（数据目录 `data/`、Unix socket 目录 `run/`）
- 监听：`127.0.0.1:25443`（仅 IPv4 本机回环；不用 5432/25540/25433）
- 库名：`iso1129pg`；一次性角色：`iso1129_pg_rw`（`LOGIN` + `CREATEDB`，拥有 `iso1129pg`）
- 日志：`/Users/supdger/agent-work/isolated-testdb-1129/postgresql/log/postgresql.log`
- 实例当前仍在运行，未停止。

### MySQL 8.4.13

- 实例目录：`/Users/supdger/agent-work/isolated-testdb-1129/mysql/`（数据目录 `data/`、专属配置 `my.cnf`、socket `mysql.sock`、PID `mysql.pid`）
- 监听：`127.0.0.1:33306`；`mysqlx=OFF`（33360 未监听）；不用 3306/33060，未触碰 `/usr/local/mysql`
- 库名：`iso1129mysql`；一次性角色：`iso1129_mysql_rw`@`127.0.0.1`（拥有 `iso1129mysql` 及 `iso1129mysql%` scratch 库的库级权限，建删探测已通过）
- 日志：`/Users/supdger/agent-work/isolated-testdb-1129/mysql/log/mysql-error.log`；stdout/stderr：`log/mysqld-stdout.log`
- 实例当前仍在运行，未停止。

## 3. 已批准迁移的应用结果（基线）

### PostgreSQL

`php bin/migrate.php` 迁移前 status / up / 迁移后 status 全部退出码 0；恢复点 `iso-testdb-2-10-1129-pg-initial`；账本 `sand_system_schema_migration` 共 **7 行**，全部 `host` / `up` / `applied` / `applied_by=iso-testdb-2-10-1129`：

| version | filename | release_version |
| --- | --- | --- |
| 0001 | 0001_baseline_1_0_0.sql | 1.0.0 |
| 0002 | 0002_add_dict_type_extension_key.sql | 1.1.0 |
| 0003 | 0003_add_lifecycle_request_stage_key.sql | 1.1.0 |
| 0004 | 0004_widen_announcement_level.sql | 1.1.0 |
| 0005 | 0005_add_dict_item_ref.sql | 1.1.0 |
| 0006 | 0006_suspend_plugin_override.sql | 1.1.0 |
| 0007 | 0007_align_metric_sample_columns.sql | 1.1.0 |

全部来自仓内现成 `server/database/migrations`，未写新迁移、未改表结构外任何代码。

### MySQL

**未应用任何迁移**，`iso1129mysql` 内 0 张表，未发生任何迁移写入。原因分两层（只读核查，未改代码、未手工翻译 SQL、未补 schema）：

- `mysql://` DSN 在 Doctrine DBAL `DsnParser` 下得到 driver=`mysql`，非合法驱动名，`status`/`up` 均退出码 1（`The given driver "mysql" is unknown`）——此入口证明的是 CLI 惯用 scheme 不被裸 `DsnParser`（无 schemeMapping）识别，失败在驱动解析层；对照 `pdo_mysql://` 因 URL scheme 不允许下划线过不了 `parse_url`，同样失败。
- 用 DBAL 合法 scheme `pdo-mysql://` 补测（证据 `evidence/mysql-pdo-mysql-supplement.md`）：连接层真实打通 MySQL 8.4.13，`up` 退出码 1、输出 `本批次迁移执行器只支持 PostgreSQL`——即 **`up` 的真实第一层限制是 `MigrationRunner::assertPostgres()`（`src/Infra/Migration/MigrationRunner.php:302-305`）的显式 PG-only 断言**；`status` 则在 PG 方言 `to_regclass` 探测处失败（MySQL 报 1305 FUNCTION does not exist）。锁机制另用 `pg_try_advisory_lock`。

即：基线 MigrationRunner 与迁移 SQL 是 PostgreSQL-only。`mysql://`/`pdo_mysql://` 在 DSN 解析层即失败、到不了 PG-only 断言；`pdo-mysql://` 真实连上后被显式 PG-only 断言与 PG 方言 SQL 阻断。三条路径均不支持 MySQL，迁移未写入一行。

## 4. Integration 结果

### 4.1 PostgreSQL 基线（main `18a97d9a`）

命令：`SAND_TEST_DB_URL=<PG DSN> vendor/bin/phpunit --testsuite integration --do-not-cache-result`

- 退出码 **1**；`Tests: 219, Assertions: 1179, Failures: 2`；Errors 0、Skipped 0。
- scratch 库 `iso1129pg_migrunner` 已由测试 tearDown 删除，事后 `scratch_db_count=0`。

两个失败及分类：

1. `NotificationRepositoryTest::testMarkOneReadIsTrueForAlreadyRead`（`tests/Integration/Module/Notification/NotificationRepositoryTest.php:169`）——**环境/测试口径缺陷（时区敏感断言）**：`read_time` 为 `timestamptz(0)`，会话时区 `America/Los_Angeles` 下同一 UTC 瞬间显示为本地偏移文本，测试却断言固定 UTC 文本前缀；未见真实覆盖行为。
2. `OrgFlowTest::testEnvironmentDoesNotTightenDevelopmentBuild`（`tests/Integration/Module/Org/OrgFlowTest.php:641`）——**实现与测试契约不一致/功能契约缺陷候选**：测试先 `install('flow')` 产生 queued 生命周期行，随后 `.phar` 上传先命中 busy guard 的 409，而非预期的 403；不是环境误判开发构建，也不是迁移基线缺陷，未观察到安全绕过，差异在错误优先级/状态码契约。

### 4.2 MySQL 基线

命令：`SAND_TEST_DB_URL=<MySQL DSN> vendor/bin/phpunit --testsuite integration --do-not-cache-result`

分两层 scheme 的结果：

- `mysql://`：退出码 **2**；`Tests: 121, Assertions: 204, Errors: 72, Skipped: 35`。72 个 error 全部是 `Doctrine\DBAL\Exception\UnknownDriver: The given driver "mysql" is unknown`（与迁移执行器同一根因，失败在驱动解析层，测试从未连上 MySQL）；35 个 skip 是测试自身的 PostgreSQL 守卫；其余 14 个通过测试不依赖数据库连接。
- `pdo-mysql://`（DBAL 合法 scheme 补测，证据 `evidence/mysql-pdo-mysql-supplement.md`）：退出码 **2**；`Tests: 121, Assertions: 204, Errors: 69, Skipped: 38`。连接层真实打通，69 个 error 全部是真实 MySQL 服务器层错误——45 `TableNotFoundException`（空库无表，因迁移从未应用）、22 `SyntaxErrorException`（PG 专有方言：`ON CONFLICT`、`BY DEFAULT AS IDENTITY`、`timestamptz`）、1 `ConnectionException`（`MigrationRunnerTest` 硬编码连 `postgres` 库并查 `pg_database`，1044 拒绝）、1 `DriverException`（`to_regclass` PG 专有函数）；38 个 skip 为 PostgreSQL 守卫。
- 两种 scheme 下均为 **0 个真实 MySQL integration 用例通过。** 这不是"通过"，而是当前基线在 MySQL 上不支持 Integration：`mysql://` 败在驱动解析层，`pdo-mysql://` 真实连上后败在空库缺表与 PG-only 方言/测试设计，测试均未走到任何真实 MySQL 业务读写。无 `iso1129mysql%` scratch 残留（scratch 机制硬编码 PG，连接 `postgres` 库即被拒，从未建库）。

### 4.3 修复分支验证（PR #135，**不属于基线结论**）

在修复分支 `fix/integration-test-determinism-1129`（HEAD `3f919169b56d50fe2fc2a370ad3a9c6c68c36ec1`，父提交为基线 `18a97d9a`，未带入 #134）上：

- 定向两个失败用例：exit 0，`OK (2 tests, 5 assertions)`；
- PG 全量 integration：exit 0，`OK (219 tests, 1180 assertions)`；
- 聚焦 unit（`Notification|PackageOps`）：exit 0，`OK (18 tests, 65 assertions)`；phpstan `--memory-limit=1G` 无错误；naming_check 无 FAIL/WARN；口令扫描 PASS。

以上是**修复分支验证结果**，不篡改、不替代 4.1 的基线结论：基线 main 的 Integration 仍是 219 tests / 1179 assertions / 2 failures / exit 1。

## 5. 插件装升卸与账本（CLI 生命周期）

### 5.1 基线 main 结果

- `php tools/package-ops check`（0.1.0 签名包，PG）：退出码 **0**，`PASS sand-hello 0.1.0 ... 签名 Ed25519 已验签`。
- `php tools/package-ops install`（同一包，PG）：退出码 **255**，PHP Fatal `Doctrine\DBAL\Exception\DriverRequired`——根因是 `tools/package-ops` 把 DSN 放进 `DriverManager::getConnection(['url' => ...])`，而 DBAL 4 不解析 `url` 键，直接要求 `driver`/`driverClass`。崩溃发生在打开账本连接之前：未连接数据库、未进入验签/解包/建目录/写账本。
- 失败后核对：账本 `sand_system_plugin`/extension/schedule 中 `sand-hello` 均为 0 行；`server/plugin/sand-hello`、`server/runtime/package-ops` 均不存在；git 状态为空。无残留副作用。
- 因此 upgrade、`--data keep` 卸载、重装、`--data delete` 卸载及真实 CLI+PG 账本变迁**在基线上全部未执行**——真实 CLI+PG 闭环在基线上**未达成**。

### 5.2 HR1-c 负向与 unit/contract（基线上已通过的 exact counts）

- CLI 负向（PG，`--db pgsql`，均不用 `--allow-unsigned`）：
  - 无签名包：退出码 1，`安装包未提供签名，按验签失败拒绝` / `FAIL 安装包验签未通过`；
  - 错误签名包：退出码 1，`安装包 Ed25519 验签未通过` / `FAIL 安装包验签未通过`；
  - 携带 migrations 包：退出码 1，zip 条目含 migrations 拒绝且带 `error_code: PLUGIN_MIGRATIONS_FORBIDDEN`。
- 聚焦 unit：`vendor/bin/phpunit --testsuite unit --filter 'PackageSignatureTest|PackageTrustFileTest|PackageTrustBuildTest|PackageOpsCliTest|PackageArchiveTest|PackageExecutorTest|DbalPluginRegistryTest|PackageJournalTest'` → 退出码 0，**`OK (131 tests, 497 assertions)`**。
- 契约：`vendor/bin/phpunit --testsuite contract --filter KernelApiTest` → 退出码 0，**`OK (19 tests, 50 assertions)`**。

### 5.3 #94/#97 聚焦 Integration（基线，真实 PG）

`--filter 'PackageOpsTest|PackageContractLifecycleTest|PluginResidueTest'`：退出码 **0**，**`OK (25 tests, 161 assertions)`**。覆盖网页入口 PackageOps 申请入队与分支、契约生命周期收尾、卸载残留 suspend/resume；PG 方言 RETURNING/jsonb 路径。仓内没有以 `#94`/`#97` 命名的专门测试类。**但它不覆盖 CLI 真实账本闭环**，不能据此声称基线 CLI 装升卸已验收。

### 5.4 修复分支结果（PR #134，**不属于基线结论**）

在修复分支 `fix/packageops-dbal4-dsn-1129` 上（改用 `DsnParser` 解析映射后的 DSN 再传给 `DriverManager::getConnection()`，scheme 白名单不变），PG 真实库 CLI 生命周期全部退出码 0：

| 步骤 | 退出码 | 结果 |
| --- | ---: | --- |
| `check` 0.1.0 签名包 | 0 | PASS，Ed25519 已验签 |
| `install` 0.1.0 签名包 | 0 | `PASS install sand-hello 0.1.0（签名已验）` |
| `upgrade` 0.2.0 签名包 | 0 | `PASS upgrade sand-hello 0.2.0（签名已验）` |
| `uninstall sand-hello --data keep` | 0 | `PASS uninstall sand-hello 0.2.0` |
| 重装 `install` 0.1.0 | 0 | `PASS install sand-hello 0.1.0（签名已验）` |
| `uninstall sand-hello --data delete` | 0 | `PASS uninstall sand-hello 0.1.0`（stderr 如实提示"删数据要连库，由迁移执行器另行执行，本次未动插件数据"） |

账本变迁逐项：

| 查询点 | `sand_system_plugin` 行状态 |
| --- | --- |
| 初始 | `sand-hello` 0 行 |
| install 0.1.0 后 | `version=0.1.0`、`state=installed`、`uninstall_time=NULL` |
| upgrade 0.2.0 后 | 同一行更新为 `version=0.2.0`、`state=installed`、`uninstall_time=NULL` |
| `--data keep` 卸载后 | 同一行 `version=0.2.0`、`state=uninstalled`、有 `uninstall_time` |
| 重装 0.1.0 后 | 同一行回到 `version=0.1.0`、`state=installed`、`uninstall_time=NULL` |
| `--data delete` 卸载后 | 同一行 `version=0.1.0`、`state=uninstalled`、有更新后的 `uninstall_time`；无 extension/schedule/hello 表残留 |

说明：**`--data delete` 的数据删除仍按仓内过渡设计留给迁移执行器**，CLI 只如实提示未动插件数据，账本行按卸载保留为 `uninstalled`；本任务未扩大范围改变该行为。文件与生成物收尾已核对：`plugin_dir=absent`，无 `iso-*`/`staged-*`/`backup-*`/journal 残留，契约生成物无 `sand-hello` 引用，git 状态干净。

MySQL 修复后对照：install 退出码 **1**，受控失败 `SQLSTATE[42S02] ... Table 'iso1129mysql.sand_system_plugin' doesn't exist`——连接层已越过 DBAL driver 缺陷、真实到达数据库层，失败原因是空库缺 `sand_system_plugin` 表。**未补表、未建 schema、未产生插件文件副作用。**

## 6. HR1-c 安装闭环验证结果

已验证（基线 + 修复后回归，证据见 `evidence/package-hr1c-summary.md` C 节）：

- **kid**：缺 kid、未知 kid、kid 来源作用域、重复 kid、部署方白名单 kid 等 schema/验签分支均有覆盖；
- **吊销**：被吊销 kid 即使公钥仍在也拒绝；轮换窗口内旧 kid 吊销后拒绝而现钥接受；只有吊销钥时 `--require-official` 失败；
- **信任根**：`php tools/package-trust-root-check.php server/config/package-trust-root.json` 退出码 0，`PASS 插件签名信任根校验通过`；单测覆盖指纹不匹配、重复公钥、坏 base64/长度、未知字段、白名单不得携带吊销表等；
- **development-only 测试钥**：`official-test-hr1c-v1` 在 development 构建可验、compiled 构建不信任测试钥、测试钥带 `official-test-` 标记；
- **先验签后解包**：篡改包、错误钥签名、缺签名、无信任钥时在 `signature` 阶段拒绝且无副作用；CLI 负向证据同样在 inspect/解包前拒绝；
- **隔离目录清理**：成功安装与验签失败后 `iso-*` 隔离目录无残留；journal/staged/backup 恢复清理路径有覆盖；
- **migrations 拒收**：zip 任一路径段、server payload、manifest 非空 migrations 字段均拒绝；真实 CLI 负例确认 `PLUGIN_MIGRATIONS_FORBIDDEN`。

必须明确的边界：

- **正式官方钥不存在于仓内**——当前 `server/config/package-trust-root.json` 的 `keys` 为空数组，这是设计如此（测试钥只在 development 构建受信）；信任根 PASS 仅是结构校验通过，不能解释为生产正式官方钥已存在；
- 本次**未运行发布构建**；
- **未验收"拒绝降级"与"反向依赖缺失"**——这两项在本任务范围外。

## 7. 修复 PR（均 OPEN、未合并）

### PR #134 — package-ops DBAL 4 DSN 修复

- URL：<https://github.com/supdger/sandadmin/pull/134>
- 分支：`fix/packageops-dbal4-dsn-1129`；HEAD 完整 SHA：`6c0daee80d8636d0b6a9620e1d9ab9b48b1e06fc`
- `gh pr view` 证据（`fix-gh-pr-view.json`）：`state=OPEN`、`closed=false`、`isDraft=false`、`mergedAt=null`、`mergeCommit=null`、`baseRefName=main`、`headRefOid=6c0daee80d8636d0b6a9620e1d9ab9b48b1e06fc`
- diff 范围：`tools/package-ops` + `server/tests/Unit/Module/Package/PackageOpsCliTest.php`（两个文件）

### PR #135 — Integration 测试确定性修复

- URL：<https://github.com/supdger/sandadmin/pull/135>
- 分支：`fix/integration-test-determinism-1129`；HEAD 完整 SHA：`3f919169b56d50fe2fc2a370ad3a9c6c68c36ec1`；父提交为基线 `18a97d9a`（**未带入** #134）
- `gh pr view` 证据：`state=OPEN`、`mergedAt=null`、`mergeCommit=null`、`headRefOid=3f919169b56d50fe2fc2a370ad3a9c6c68c36ec1`
- diff 范围：`server/tests/Integration/Module/Notification/NotificationRepositoryTest.php` + `server/tests/Integration/Module/Org/OrgFlowTest.php`（两个测试文件，未改生产代码）

独立验收子代理（dv-verifier-swe，未参与实现）已核对：两个 PR 的 diff 范围与声称一致、#135 父提交确为基线、两者均为未合并状态、证据文件与摘要一致。

## 8. 边界声明（本任务严格遵守）

- 没有碰现有业务库或旧任务库；只操作本任务新建的 `iso1129pg` 与 `iso1129mysql`；
- 没有清空非本任务新建的库；MySQL 空库保持空库，未补表；
- 没有合并任何 PR、没有发布、没有出生产包；没有 `gh pr merge`；
- 没有 force push、`reset --hard`、`--no-verify`、`git add -A` / `git add .`；
- 没有访问 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`；
- 没有打开 Devin 图形界面/云端、Cursor、CloudAgent；
- 应用类服务（Webman 等）未启动；本任务只运行两个数据库隔离实例，且保持运行。

## 9. 总结论（诚实口径）

1. PostgreSQL 主线既定迁移（0001–0007）与全量 Integration **已真实跑**：迁移 exit 0、账本 7 行；基线 Integration exit 1、219 tests / 1179 assertions / **2 个确定性失败**，已分别定性（时区敏感断言；busy guard 409/403 契约不一致），并已开未合并修复 **PR #135**（修复分支上 PG full integration exit 0、219 tests / 1180 assertions）。
2. HR1-c 大部分机制有真实证据：负向验签、migrations 拒收、信任根结构、development-only 测试钥、先验签后解包、隔离目录清理、unit 131 tests / contract 19 tests 全通过。
3. 但**基线 CLI 生命周期被 #134 的 DBAL 4 DSN 缺陷阻断**（install exit 255，账本闭环在基线上未达成）；该闭环是在修复分支 `fix/packageops-dbal4-dsn-1129`（**PR #134**，OPEN 未合并）上跑通的：check/install/upgrade/uninstall keep/reinstall/uninstall delete 全 exit 0，账本变迁逐项有证据。`--data delete` 的数据删除按仓内过渡设计仍留给迁移执行器。
4. MySQL 8.4 隔离库已建好、连接验证通过、并跑了既定入口，但**因当前基线没有 MySQL 迁移/Integration 支持**：`mysql://`/`pdo_mysql://` 在 DSN 驱动解析层即失败；DBAL 合法 scheme `pdo-mysql://` 真实连上后，`up` 被 `MigrationRunner::assertPostgres()` 显式「只支持 PostgreSQL」断言阻断，`status` 与 Integration 测试被 PG 方言 SQL（`to_regclass`/`ON CONFLICT`/`IDENTITY`/`timestamptz`）与空库缺表阻断。迁移未应用一行、0 个真实 MySQL integration 通过、修复后 install 也受控停在缺 `sand_system_plugin`。**这不能算完成"两套库都跑通"**——这是本任务的主要卡点/未满足项，而不是已完成项；达成它需要单独的 MySQL 方言迁移与 Integration 支持工作，超出本任务授权范围。

## 10. 证据文件索引

- `START.md`（任务启动与基线）
- `evidence/pg-integration-summary.md`（PG 迁移/账本/Integration/失败分类；附 pg-connection-verify、pg-migrate-*、pg-migration-ledger、pg-phpunit-integration、pg-timezone-check、pg-scratch-db-check、pg-failure-analysis 等日志与退出码）
- `evidence/mysql-integration-summary.md`（MySQL 迁移执行器与 Integration 入口真实失败分层；附 migrate-status/up、phpunit-integration、mysql-tables、mysql-dbstate）
- `evidence/mysql-pdo-mysql-supplement.md`（`pdo-mysql://` 合法 scheme 补测：up 真实第一层限制为显式 PG-only 断言、Integration 真实 MySQL 层错误分布；附 pdomigrate-status/up、pdo-phpunit-integration、pdo-mysql-post-state、pdo-secret-scan）
- `evidence/package-hr1c-summary.md`（测试包准备、基线 CLI check/install、HR1-c 负向与 unit/contract、#94/#97 聚焦 Integration、MySQL 对照、口令扫描；附 pg-cli-*、pg-ledger-*、hr1c-*、pg-phpunit-package-focus 等）
- `evidence/packageops-fix-summary.md`（PR #134 修复、PG 生命周期闭环账本逐项、MySQL 受控失败、PR 证据；附 fix-pg-cli-*、fix-pg-ledger-*、fix-mysql-*、fix-gh-pr-view.json 等）
- `evidence/integration-test-fix-summary.md`（PR #135 根因与修复、验证矩阵；附 itfix-* 日志与 itfix.diff）
- 口令扫描证据：`evidence/secret-scan.txt`、`evidence/secret-scan-final.txt`、`evidence/fix-secret-scan.txt`、`evidence/itfix-secret-scan.txt`（均无命中）

## 11. 本任务使用过的子代理档案

`dv-scout`、`dv-implementer`、`dv-implementer-sonnet`、`dv-executor`、`dv-verifier-swe`（均为 SWE-2.1 High 档案；实际模型记录见第 1 节）。
