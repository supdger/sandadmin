# conn-reuse-rebase-2-2-1129 RESULT

## 结果结论

已把既有 PR #139 的分支 `fix/conn-reuse-ready-2-2-1129` 变基到当前主线，并在原 PR 上更新；没有新开重复 PR、没有关闭原 PR、没有合并、没有发布。当前 PR 保持 OPEN、未合并，交技术总监验收。

- PR：https://github.com/supdger/sandadmin/pull/139
- 分支：`fix/conn-reuse-ready-2-2-1129`
- 新 head：`6e8f20d0378631050bc9d6c3b69039cc0ee6302a`
- 差异范围：`origin/main...fix/conn-reuse-ready-2-2-1129`（`1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364...6e8f20d0378631050bc9d6c3b69039cc0ee6302a`），7 个提交，51 个文件，约 +2078/-100 行。
- 推送方式：只对该分支执行 `git push --force-with-lease=fix/conn-reuse-ready-2-2-1129:2cce5c806b19053a8543aa708027014452f17213 origin fix/conn-reuse-ready-2-2-1129`；未强推 main 或其他分支，未用不带 lease 的 force，未用 `--no-verify`。
- 工作流：`.github/workflows` 相对主线变更数为 0；未改仓库设置，未把任何新检查加成必过。

## 模型与执行方式

- 主 Agent 实际模型：SWE-2.1 High，精确 ID `swe-2-1-high`。
- 子 Agent：未使用；本轮没有开下级会话。
- 未使用 Cursor、云端、CloudAgent、Fable、Fusion、Opus、Ultrafast。

## 主线核对

- 开工时核到的 `origin/main`：`1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`。
- 收口前再次 fetch 后核到的 `origin/main`：`1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`。
- `git merge-base origin/main HEAD`：`1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`。
- `git rev-list --left-right --count origin/main...HEAD`：`0	7`，即 behind 为 0。
- 本地与远程分支 head 推送后一致：`6e8f20d0378631050bc9d6c3b69039cc0ee6302a`。

## 变基与冲突处理

变基成功。原冲突文件为：

1. `server/config/database.php`：保留 #138 已合入的可静态分析双库环境变量解析结构，不回退到旧闭包/硬编码 PostgreSQL 形状；本单只在其上补充 `connect_timeout`（最终该文件相对主线只有这一行新增）。
2. `server/src/Infra/Db/DbalConnection.php`：保留本单的进程级连接账本设计，`DbalConnection::connection()` 继续委托 `ProcessDatabase::fromConfig(...)->dbal()`，不接回主线直接 `DriverManager` 建连路径。

变基后又按总监要求修正双库语义：`ProcessDatabase` 使用 #138 的 `DatabaseConfig::normalize()` 识别活动驱动，支持 `pdo_pgsql` 与 `pdo_mysql`，按驱动生成 PDO DSN；`config/container.php` 优先读取 `database.default` 对应连接，避免把 MySQL 配置送进 PostgreSQL 路径。

## 双库连接复用结论

### PostgreSQL

PostgreSQL 进程复用与断线懒重建保持：

- 同一进程内 PDO 与 DBAL 共享同一物理连接；
- 每个请求/任务周期开始只重置探活标记，不主动连库；
- 当前执行单元第一次取连接时用 `SELECT 1` 探活；
- 连接类故障后当前操作仍失败，下一次取连接时重建；
- 事务残留收尾仍先尽力回滚并报告，不假装失败中的事务可以继续。

覆盖测试包括 `testSameProcessConnectionIsSharedByPdoAndDbal`、`testTerminatedConnectionIsRebuiltOnNextUse`、Doctrine/ThinkORM/Illuminate 残留事务回归。

### MySQL

MySQL 没有走 PostgreSQL 驱动，且进程复用已一并补上：

- 新增 `ProcessMysqlDriver extends AbstractMySQLDriver`；
- `ProcessDatabase::dbal()` 对 `pdo_mysql` 选择 `ProcessMysqlDriver`，对 `pdo_pgsql` 选择 `ProcessPgsqlDriver`；
- 两者都经共享的 `ProcessPdoConnection` 代理同一进程物理 PDO；
- DBAL params 明确携带 `driver => pdo_mysql/pdo_pgsql`、host、port、dbname、user、password、charset，修复 `getParams()['driver']` 为空的问题；
- `testDbalConnectionEntryUsesMysqlPlatform` 在真实隔离 MySQL 上验证入口使用 MySQL platform，不是 PostgreSQL platform；
- `testMysqlConnectionIsSharedByPdoAndMysqlDbalDriver` 与 MySQL 断线重建测试验证进程复用和懒重建。

## `/health/ready` 与 `/health/live`

- `/health/ready` 的数据库探针是“可写”，不是“能连上”。
- PostgreSQL 仍检查 `pg_is_in_recovery()` 与 `current_setting('transaction_read_only')`。
- MySQL 使用等价检查：`@@global.read_only`、`@@global.super_read_only`、`@@session.transaction_read_only`。
- MySQL 迁移目录按真实平台选择 `server/database/migrations/mysql`，PostgreSQL 仍用基础 `server/database/migrations`；迁移就绪继续校验账本形状、校验和、序列以及每个 host 版本均有 `direction=up/status=applied` 行。
- `/health/live` 仍只经 `LivenessProbe::respond()` 返回存活应答，不查数据库、不查 Redis；本单没有把它改成依赖数据库或 Redis。
- Redis 只有 cache/session/rate-limit 配置真实选择 Redis 时才参与就绪检查。当前隔离环境未启用 Redis，响应中 `checks.redis.status` 为 `disabled`，不参与否决；集成测试在 PG 与 MySQL 两侧都断言了这一点。没有做真实 Redis 集成，也没有假报做过。

## 本地验证证据

以下命令均在本任务专用 worktree `/Users/supdger/agent-work/assistant/conn-reuse-rebase-2-2-1129/worktree` 中执行。

### 定向集成

- 隔离 PostgreSQL（`127.0.0.1:25443`，库 `iso1129pg`）定向 PG 测试：11 tests，106 assertions，退出码 0。
- 隔离 MySQL（`127.0.0.1:33306`，库 `iso1129mysql`）定向 MySQL 测试：8 tests，55 assertions，退出码 0。

### 完整单元

`cd server && vendor/bin/phpunit --testsuite unit`

- 结果：`OK (1187 tests, 8535 assertions)`
- 退出码 0。

### 完整集成：隔离 PostgreSQL

`SAND_TEST_DB_URL` 指向 `pgsql://...@127.0.0.1:25443/iso1129pg`（口令不回显）后运行 `cd server && vendor/bin/phpunit --testsuite integration`

- 结果：`OK, but some tests were skipped! Tests: 240, Assertions: 1353, Skipped: 8.`
- 退出码 0。
- 8 个 skip 是 8 个 MySQL 专用新增测试；其 guard 明确要求 `SAND_TEST_DB_URL` 指向 MySQL，因此在 PostgreSQL 档位跳过。不是未解释的随机跳过。

### 完整集成：隔离 MySQL

`SAND_TEST_DB_URL` 指向 `mysql://...@127.0.0.1:33306/iso1129mysql`（口令不回显）后运行 `cd server && vendor/bin/phpunit --testsuite integration`

- 结果：`OK, but some tests were skipped! Tests: 240, Assertions: 1307, Skipped: 11.`
- 退出码 0。
- 11 个 skip 是 11 个 PostgreSQL 专用测试；其 guard 明确要求 `SAND_TEST_DB_URL` 指向 PostgreSQL，因此在 MySQL 档位跳过。不是未解释的随机跳过。

### PHPStan

`cd server && vendor/bin/phpstan analyse --no-progress`

- 结果：`[OK] No errors`
- 退出码 0。
- 说明：本机 PHP CLI 默认 `memory_limit=128M` 时 PHPStan 子进程曾因内存不足崩溃；未改仓库门禁配置，只在本次 shell 通过临时 `PHP_INI_SCAN_DIR=/tmp/sandadmin-phpini-139` 提供 `memory_limit=1G` 后复跑通过。该临时 ini 在 `/tmp`，不是仓库改动。

### PR 快档

`PHP_INI_SCAN_DIR=/tmp/sandadmin-phpini-139 tools/pre-merge.sh --fast`

- 结果：`全部门禁通过`
- 退出码 0。
- 覆盖：PHP 语法、模块测试目录、契约一致性、路由权限、危险函数、输入输出禁令、出站 HTTP、dev-only、TypePHP diff（FAIL=0/WARN=0）、strict types、PHPStan level max、deptrac、命名自查、基线只减不增、前端 frozen install/typecheck/eslint/vitest、PHPUnit unit。
- 前端 vitest：125 个文件通过；536 通过、2 skipped（538 总数）。
- 命名自查无 FAIL；仅有注释占比 INFO（PHP 5.1%、TS 11.1%），无 WARN 需要逐条解释。

## GitHub PR 状态与检查

推送后核到：

- state：OPEN
- mergedAt：null
- isDraft：false
- mergeable：MERGEABLE
- mergeStateStatus：CLEAN
- headRefOid：`6e8f20d0378631050bc9d6c3b69039cc0ee6302a`

GitHub 因 push/pull_request 触发了两组同 SHA 检查。已观察到的远端结果：

- `快档：pre-merge --fast（本地同一套门禁）`：两组同 SHA 任务均 pass（3m54s、3m2s）
- `dependency-audit`：pass
- `phpstan`：pass
- `phpunit`：pass
- `security-regression`：pass
- `postgres-integration-pg15`：pass
- `postgres-integration-pg17`：pass

这些是该 PR 分支上的检查，不把主线慢档或合入后主线检查写成全部绿。

## 数据库与密钥边界

- 只使用本任务指定隔离库：PostgreSQL `127.0.0.1:25443/iso1129pg`、MySQL `127.0.0.1:33306/iso1129mysql`。
- 未碰现有业务库和旧任务库；未占用 5432、25540、25433、3306；未动本机原有 MySQL 数据目录或 `/usr/local/mysql`。
- 两套隔离库没有停、清、drop 或 rebuild；测试后仍在监听指定隔离端口。
- 只读取本任务需要的隔离库口令文件；口令未写入聊天、RESULT、PR 或仓库。`~/agent-work/isolated-testdb-1129/secrets/` 文件权限仍见为 0600，未改权限。
- 未做 Redis 限流真实集成，未另开限流表过期行清理任务，未处理 utf8mb4 校对规则遗留。

## 禁止项确认

- 未改 `.github/workflows`。
- 未改仓库设置，未新增必过检查。
- 未合并、未发布。
- 未新开重复 PR，未关闭 #139。
- 未对 main 或其他无关分支强推。
- 未 `reset --hard` 丢未提交改动；未 `git add -A`；未 `--no-verify`；未 `--admin`。
- 未跑“恢复Claude编排.sh”；未使用 Cursor、云端、CloudAgent。
- 未做冻结项，未开总设计/Fable/Carbon/收口技术稿目录。

## 卡点与遗留

- 本机 PHP CLI 128M 内存导致 PHPStan 首次本地运行崩溃；已通过本次进程临时 ini 提限解决，门禁本身未改。这不是代码静态错误。
- `composer install` 曾按包发布逻辑覆盖 `server/webman` 与 `server/windows.php`，已在提交前发现并恢复；最终分支差异不包含这两个文件。
- 无剩余卡点。

## 收尾时补充

最终复核时间点在推送及远端检查完成后：

- 再次 `git fetch origin --prune` 后，`origin/main` 仍为 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`。
- 本地 head、远程分支 head 均为 `6e8f20d0378631050bc9d6c3b69039cc0ee6302a`。
- `merge-base` 为 `1fde3aac9d2c3921516ba5c0a506e9ed9c0d7364`，`origin/main...HEAD` 为 `0	7`。
- 工作区 dirty count 为 0。
- `.github/workflows` 变更数为 0。
- PR #139 最终核到：OPEN、mergedAt=null、isDraft=false、mergeable=MERGEABLE、mergeStateStatus=CLEAN、head=`6e8f20d0378631050bc9d6c3b69039cc0ee6302a`。
- 远端同 SHA 两组 `快档：pre-merge --fast（本地同一套门禁）` 均 pass；dependency-audit、phpstan、phpunit、security-regression、postgres-integration-pg15、postgres-integration-pg17 均 pass。
