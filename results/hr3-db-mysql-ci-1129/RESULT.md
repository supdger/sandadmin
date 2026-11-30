# RESULT — hr3-db-mysql-ci-1129

## 模型与执行方式

- 主会话模型：`swe-2-1-high`。证据：本任务 `model.txt` 为 `swe-2-1-high`；Devin CLI 日志 `devin_20261129-183134_91366.log` 记录 `model_input=swe-2-1-high resolved_model=SWE-2.1 resolved_model_uid=swe-2-1-high`。
- 子代理：未使用；未开下级会话。
- 未使用 Fable、Fusion、Opus、Ultrafast、Cursor、CloudAgent，未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

## 主线 SHA 核对

- 开工时 `origin/main`：`399e5d7b646d771c5488ae9d6060d80fd9f4b79c`。
- 该 SHA 就是任务指定的 #139 合并提交；`git merge-base --is-ancestor 399e5d7b646d771c5488ae9d6060d80fd9f4b79c origin/main` exit 0，`399e5d7..origin/main` 计数为 0。
- 独立工作树：`/Users/supdger/agent-work/assistant/hr3-db-mysql-ci-1129/worktree`，从 `origin/main` 新建分支 `ci/mysql-integration-1129`。
- 收口时再次 `git fetch origin main` 后 `origin/main` 仍为 `399e5d7b646d771c5488ae9d6060d80fd9f4b79c`；分支 head 为 `e46d0aa1adf9105ae81e830301d0987fdb51fdf5`，相对 `origin/main` ahead=1、behind=0。

## 做了什么

改动范围只有两份 CI workflow，diff 为 2 files changed, 87 insertions, 58 deletions：

1. `.github/workflows/merge-gates.yml`
   - 新增 `mysql-integration` job，检查名 `mysql-integration-mysql8.4`。
   - 与 `postgres-integration` 对齐：MySQL 8.4 服务容器、`SAND_TEST_DB_URL`、`composer install`、`php bin/migrate.php up --recovery-point=...` 统一迁移执行器铺库、断言 `sand_system_user` 基线表存在，然后执行 `vendor/bin/phpunit --testsuite integration --do-not-cache-result`。
   - 基线未就绪时直接 exit 1，不按“测试跳过但显示绿”的口径放行。
2. `.github/workflows/merge-gates-slow.yml`
   - 既有 MySQL 8.4 槽位不再登记 `known_failure`，撤掉 job/step 级 `continue-on-error`。
   - 三个数据库槽位统一走 `php bin/migrate.php up`；删除原来 MySQL 专用 `glob("database/migrations/*.sql")` 直执行路径，避免把 `.down.sql` 当升级脚本。
   - 基线表未就绪直接失败；删除原“MySQL 方言就绪断言（已知失败）”占位步骤。
   - 未改慢档无关 e2e 槽位；`e2e-slot` 原有 `continue-on-error: true` 保持不动。

是否把新检查加成必过：否。未改仓库设置、分支保护、required checks，未执行任何设置类 API 写操作。

## 本地验证

- `cd server && composer install --no-interaction --prefer-dist`：exit 0。该命令的发布钩子一度覆盖 `server/webman`/`server/windows.php`；已用 `git restore -- server/webman server/windows.php` 还原，最终提交不含这两个文件。
- YAML 解析：`.github/workflows/merge-gates.yml` 与 `.github/workflows/merge-gates-slow.yml` 均 parse ok。
- 抽取 workflow run 块并替换 matrix/GitHub 表达式后 `bash -n`：相关 run 块均 exit 0。
- 新增 PHP 断言片段 `php -l`：exit 0。
- `git diff --check`：exit 0。
- `python3 ~/.codex/tools/scan_change_quality.py <worktree>`：`changed_paths=2 code_paths=0 failures=0`，exit 0。
- 提交前 staged-content review：prepare/record/check 均 exit 0，staged tree `77c05c108081a0075384f2e47aaa217eed102066`。
- `python3 tools/naming_check.py notes --diff ...`：exit 0。 workflow 不是 code/sql 命名检查对象；无 FAIL。
- 隔离 MySQL 状态（`127.0.0.1:33306` / `iso1129mysql`，口令仅从本任务指定 secrets 文件读入进程，未写入 RESULT/仓库/PR）：
  - `php bin/migrate.php status`：exit 0，host/0001–0007 均为 `up/applied`。
  - `php bin/migrate.php up --recovery-point="hr3-db-mysql-ci-1129-local-check"`：exit 0，输出“无待执行迁移”。
  - 收口复测 `php bin/migrate.php status` 仍 exit 0，0001–0007 仍均 applied；`nc -z 127.0.0.1 33306` exit 0，隔离库未停。
- 隔离 MySQL integration：`vendor/bin/phpunit --testsuite integration --exclude-filter 'MigrationRunnerTest' --do-not-cache-result --display-skipped` exit 0；236 tests / 1211 assertions / 11 skipped。11 个 skip 全部是 `ProcessDatabasePgTest` 与 `ReadinessCheckerPgTest` 在 MySQL URL 下按设计跳过的 PostgreSQL 专属用例。
  - 本地明确排除 `MigrationRunnerTest` 的原因：该测试会创建/删除 `<库名>_migrunner` scratch 库，而本机授权只允许使用既有隔离实例/库，不允许借测试隐式建库。CI ephemeral MySQL 中未排除，完整跑过（见下）。
- `tools/pre-merge.sh --fast`：
  - 首次本机直接运行 exit 1；唯一失败是 PHPStan child process 达到本机 PHP CLI 默认 `memory_limit=128M`。
  - 用本任务目录临时 ini（仅 `memory_limit=1G`，不改系统 PHP 配置）执行 `PHP_INI_SCAN_DIR=/Users/supdger/agent-work/assistant/hr3-db-mysql-ci-1129/php-ini tools/pre-merge.sh --fast`：exit 0，输出“全部门禁通过”。其中 PHPStan level max `[OK] No errors`，前端 tsc/eslint/vitest 通过，PHPUnit unit 1187 tests / 8535 assertions 通过。

## PR 与 CI 证据

- PR：https://github.com/supdger/sandadmin/pull/140
- state：OPEN；`mergedAt=null`；`mergedBy=null`；非 draft；`mergeStateStatus=CLEAN`（这里的 CLEAN 是 GitHub 合并状态，不代表已合并）。
- base：`main`；head 分支：`ci/mysql-integration-1129`；head SHA：`e46d0aa1adf9105ae81e830301d0987fdb51fdf5`。
- 提交：`e46d0aa1adf9105ae81e830301d0987fdb51fdf5`，父提交 `399e5d7b646d771c5488ae9d6060d80fd9f4b79c`，主题 `ci(merge-gates): add mysql integration coverage`。
- 差异范围：仅 `.github/workflows/merge-gates.yml` 与 `.github/workflows/merge-gates-slow.yml`；未提交隔离库数据、口令、本机实例配置、临时文件或 agent 状态文件。

PR 自己触发的 pull_request 快档：

- `merge-gates` run：https://github.com/supdger/sandadmin/actions/runs/46342694135 ，event=`pull_request`，head SHA=`e46d0aa1adf9105ae81e830301d0987fdb51fdf5`，status=completed，conclusion=success。
- 该 run 全部 job success：`快档：pre-merge --fast`、`phpunit`、`phpstan`、`security-regression`、`postgres-integration-pg15`、`postgres-integration-pg17`、`mysql-integration-mysql8.4`。
- `mysql-integration-mysql8.4` job：https://github.com/supdger/sandadmin/actions/runs/46342694135/job/141597800666 ，success。日志显示统一迁移执行器完成 host/0001–0007；随后完整 integration 为 `Tests: 240, Assertions: 1307, Skipped: 11`，结论 `OK, but some tests were skipped!`。skip 为对方言 PostgreSQL 专属用例在 MySQL URL 下的预期跳过；基线表断言已先硬通过，不是空库全跳过。
- `dependency-audit` pull_request run：https://github.com/supdger/sandadmin/actions/runs/46342694193 ，status=completed，conclusion=success。
- 分支 push 也产生了一组同 SHA 重复检查；对应 `merge-gates` push run `46342644400` 与 `dependency-audit` push run `46342644371` 也都是 success。验收口径以 PR pull_request run 为准。

未把主线慢档或合入后主线检查写成全部绿：慢档只在 main push/每日定时/手动触发运行，本 PR 未合入，改动后的慢档没有实际运行记录；本结果只声明该 PR 自己的快档与 dependency-audit 通过。

## 禁用事项确认

- 是否碰现有业务库或旧任务库：否。
- 是否清空过非本任务新建的库：否。未 drop/truncate/清空任何既有库；只在任务指定的隔离 MySQL 库执行状态核对、幂等 `migrate up` 与 integration，integration 按测试自身约定清理/重建测试夹具行。
- 是否停/清两套隔离库：否；未停止、未清理，MySQL 33306 收口仍可连通。
- 是否占用本机 5432、25540、25433、3306：否；本机验证只用 127.0.0.1:33306。GitHub Actions ephemeral runner 内服务容器按 CI 需要使用了其自身环境端口。
- 是否动本机原有 MySQL 数据目录或 `/usr/local/mysql`：否。
- 是否改仓库设置或新增必过检查：否。
- 是否合并 PR、发布、出生产包：否。未执行 `gh pr merge`、tag/release/发布命令。
- 是否强推、`reset --hard`、`--no-verify`、`git add -A`、`--admin`：否。
- 是否打开 Devin.app GUI / 跑桌面程序 / 跑“恢复Claude编排.sh”：否。
- 是否打断其他作业或手动拉起队列：否。

## 卡点与说明

- 本地 PHP CLI 默认 memory_limit=128M 导致首次 `tools/pre-merge.sh --fast` 的 PHPStan 子进程内存不足；未改系统配置，使用本任务临时 ini 后同一快档完整通过。
- 本机未运行会隐式建/删 scratch 库的 `MigrationRunnerTest`；该用例已在 PR CI 的 ephemeral MySQL 8.4 服务中随完整 integration 跑过并通过。
- `tools/pre-merge.sh` 文件头仍有“MySQL 方言层未落地/CI 已知失败”的旧文字；这是本次范围外的本地脚本说明，未改动。CI workflow 中对应旧口径已按本任务撤掉。
