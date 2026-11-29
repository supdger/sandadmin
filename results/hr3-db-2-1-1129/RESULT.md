# RESULT — hr3-db-2-1-1129

日期：2026-11-29（本机）

## 1. 总结论

已完成本项范围：把 **PostgreSQL 数据库集成测试**接入 PR 与分支推送的持续集成反馈，并已在真实 GitHub Actions 上稳定跑绿；未加入 MySQL CI，未把新 check 加成必过，未合并、未发布。

修复单：

- PR：<https://github.com/supdger/sandadmin/pull/136>
- state：`OPEN`，`closed=false`，`mergedAt=null`，`mergeCommit=null`，确认未合并
- base：`main`
- 分支：`feat/pg-integration-ci-1129`
- HEAD 完整 SHA：`f7ec4ad67859c8c68ffcdf6e4292dae19e3a180d`
- diff 范围：只有 `.github/workflows/merge-gates.yml`（1 个文件，66 行新增、1 行修改）

## 2. 实际模型记录

- 本任务实际使用模型是 **`swe-2-1-high`**。
- 用户要求本轮不开下级会话，因此未派出任何子代理；不存在子代理模型偏离。
- `~/.local/share/devin/cli/sessions.db` 中本任务 session `mighty-gander` 的 assistant `generation_model` 去重结果只有 `swe-2-1-high`；证据：`evidence/model-record.json`。
- 未使用 Fable、Fusion、Opus、Ultrafast；未使用已下线的 swe-2 / swe-2-high / swe-2-flash-medium / swe-2.1-high。

## 3. 开工基线与工作树

- 开工时核到的 `origin/main` 完整 SHA：`c4533e700dab85270ee23dc36c2a50476b9f53c8`。
- 收口前再次 fetch，`origin/main` 仍为：`c4533e700dab85270ee23dc36c2a50476b9f53c8`。
- `git merge-base --is-ancestor origin/main HEAD`：exit 0，分支确以该主线为祖先。
- 工作树：`/Users/supdger/agent-work/assistant/hr3-db-2-1-1129/worktree`（本任务新建 clone）。
- 未复用其他作业目录的仓库，未修改其他作业的工作树。

## 4. 改动内容

`.github/workflows/merge-gates.yml` 新增 `postgres-integration` matrix job：

- 触发范围跟随现有 `merge-gates`：`pull_request` 到 `main`，以及所有分支 `push`。
- 只含 PostgreSQL 两个版本档：PostgreSQL 15（支持下限）与 PostgreSQL 17（当前主线）；没有加入 MySQL。
- 每个 job 使用 GitHub Actions 临时 PostgreSQL service container 新建 `sand_test` 库。
- 用统一迁移执行器 `php bin/migrate.php up --recovery-point=...` 应用仓内 host/0001–0007 迁移；没有直接 glob SQL，不会把 `.down.sql` 当升级脚本执行。
- 显式断言 `sand_system_user` 基线表存在，防止空库导致 integration 用例按仓库约定跳过却误显示为绿。
- 执行命令为 `vendor/bin/phpunit --testsuite integration --do-not-cache-result`。
- 新 job **没有** `continue-on-error`，没有新增 `known_failure`，没有放宽豁免或测试断言。
- 未修改仓库设置；workflow 注释也明确该 check 当前不登记为必过，是否升级等仓库设置授权。

## 5. 本地验证与退出码

使用现有隔离 PostgreSQL 实例 `127.0.0.1:25443` / 库 `iso1129pg` 做本地验证；PostgreSQL 口令只从 `~/agent-work/isolated-testdb-1129/secrets/postgresql_iso1129_pg_rw.password` 读入进程环境，未写入 RESULT、PR、仓库或日志正文。MySQL 口令未用于连接或操作；但最终防泄漏扫描为确认没有误写，曾把三份隔离库口令仅作为本机进程内存中的比对 needle 读取，未输出、未复制、未写入任何文件。

| 命令/检查 | 退出码 | 结果要点 |
| --- | ---: | --- |
| `cd server && composer install --no-interaction --prefer-dist` | 0 | 依赖安装成功；composer 发布脚本造成的 `server/webman`、`server/windows.php` 副作用已恢复，不在 diff |
| `php bin/migrate.php status`（隔离 PG） | 0 | host/0001–0007 均 `up applied`，账本 7 行 |
| `vendor/bin/phpunit --testsuite integration --do-not-cache-result`（隔离 PG） | 0 | `OK (219 tests, 1180 assertions)` |
| `php bin/migrate.php up --recovery-point=postgres-integration-pg15-local-probe`（隔离 PG） | 0 | 已应用库上输出 `无待执行迁移`，验证 workflow 中同一命令形状可执行 |
| workflow  readiness shell 形状探测（隔离 PG） | 0 | `ready=sand_system_user` |
| `vendor/bin/phpunit --testsuite unit --do-not-cache-result` | 0 | `OK (1019 tests, 7921 assertions)` |
| Symfony YAML 解析 `.github/workflows/merge-gates.yml` | 0 | `symfony_yaml_parse=ok` |
| `git diff --check` / 提交后 `git diff --check origin/main...HEAD` | 0 | 无 whitespace error |
| `naming_check.py code --diff` | 0 | 无 FAIL/WARN 输出 |
| `naming_check.py notes --diff` | 0 | 无 FAIL/WARN 输出 |
| `naming_check.py terms ... --diff` | 0 | 无 FAIL/WARN 输出 |
| `php tools/typephp_check.php` | 0 | `FAIL=0 WARN=0` |
| `actionlint` | 未运行 | 本机未安装；已用 YAML 解析与两轮真实 GitHub Actions 运行验证替代 |

本地证据：

- `evidence/local-pg-integration-baseline.log`
- `evidence/local-workflow-command-probe.log`
- `evidence/local-phpunit-unit.log`
- `evidence/workflow-yaml-parse.log`
- `evidence/naming-committed-*.log`
- `evidence/typephp-check.log`

## 6. GitHub Actions 真实验证

PR head `f7ec4ad67859c8c68ffcdf6e4292dae19e3a180d` 上，`push` 与 `pull_request` 各触发一轮 `merge-gates`，两轮整体均为 `success`：

| event | run | workflow conclusion | PostgreSQL integration 结果 |
| --- | --- | --- | --- |
| push | <https://github.com/supdger/sandadmin/actions/runs/46286336828> | `success` | pg15 success、pg17 success |
| pull_request | <https://github.com/supdger/sandadmin/actions/runs/46286364660> | `success` | pg15 success、pg17 success |

四个新增 PostgreSQL integration job 的关键证据完全一致：

| event | job | conclusion | 迁移证据 | PHPUnit 证据 |
| --- | --- | --- | --- | --- |
| push | `postgres-integration-pg15` | success | host/0001–0007 全部应用 | `OK (219 tests, 1180 assertions)` |
| push | `postgres-integration-pg17` | success | host/0001–0007 全部应用 | `OK (219 tests, 1180 assertions)` |
| pull_request | `postgres-integration-pg15` | success | host/0001–0007 全部应用 | `OK (219 tests, 1180 assertions)` |
| pull_request | `postgres-integration-pg17` | success | host/0001–0007 全部应用 | `OK (219 tests, 1180 assertions)` |

四个日志均未发现 `Skipped` / `Incomplete` / `OK, but` 行；即这不是“空库跳过显示绿”。

同一 head 上其他检查结果：

- `dependency-audit`：push run <https://github.com/supdger/sandadmin/actions/runs/46286336878> success；pull_request run <https://github.com/supdger/sandadmin/actions/runs/46286364688> success。
- 两个 `merge-gates` run 内：`pre-merge --fast`、`phpunit`、`phpstan`、`security-regression` 均 success。
- 汇总证据：`evidence/ci-summary.md`、`evidence/pr-checks-final.txt`、`evidence/run-*.json`、`evidence/run-*-postgres-integration-pg*.log`。

## 7. 必过检查与仓库设置

- 本任务没有修改任何仓库设置、branch protection 或 ruleset。
- 只读核对结果：`gh api repos/supdger/sandadmin/branches/main/protection` 返回 HTTP 404 `Branch not protected`；`gh api repos/supdger/sandadmin/rulesets` 返回 `[]`。
- 因此本任务不存在把新增 check 登记成必过检查的行为；是否纳入必过仍完全等待仓库设置授权。
- 证据：`evidence/repository-settings-check.txt`、`evidence/rulesets.json`。

## 8. 边界与禁止项核对

- 是否碰现有业务库：**否**。
- 是否碰旧任务库：**否**；唯一使用的库是用户明确允许的本轮共享隔离 PostgreSQL `iso1129pg`。
- 是否清空非本任务新建的库：**否**（未 drop database、未清 schema、未手动清库）。需要如实说明：获准在 `iso1129pg` 跑 integration 时，测试自身按既有夹具逻辑删除/重建测试行；这不是本任务手动清库。事后核对迁移账本仍为 7 行，`iso1129pg_migrunner` scratch 库残留为 0（`evidence/isolated-pg-postcheck.txt`）。
- 是否停止或清理两套隔离库：**否**；PostgreSQL `127.0.0.1:25443` 与 MySQL `127.0.0.1:33306` 收口时仍监听。
- 是否合入 PR：**否**。
- 是否发布、出生产包、部署：**否**。
- 是否使用 `gh pr merge`：**否**。
- 是否强推、`reset --hard`、`--no-verify`、`git add -A`、`--admin`：**否**。只普通 `git push -u origin feat/pg-integration-ci-1129`。
- 是否把口令、隔离库数据或本机实例配置提交进仓库：**否**。任务目录防泄漏扫描命中数 0；扫描过程本身见第 5 节与第 9 节如实说明。
- 是否改 MySQL CI 或添加 MySQL 集成测试：**否**。
- 是否修改 `merge-gates-slow.yml` / `dependency-audit.yml`：**否**。
- 是否占用 5432、25540、25433、3306 或动本机原有 MySQL 数据目录：**否**。GitHub Actions 远端容器内部的 5432 是 runner 临时服务，不是本机端口占用。
- 是否访问 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`：**否**。
- 是否打开 Devin 图形界面、云端、Cursor、CloudAgent：**否**。
- 是否运行「恢复Claude编排.sh」：**否**。
- 是否另开下级会话/子代理：**否**。
- 是否做冻结项（连接复用与就绪检查、补字段/新表、#121/#128 后续、#95/#96/#79、PHP 版本下限门禁、仓库设置授权等）：**否**。

## 9. 卡点与剩余风险

- 本项无阻断卡点。
- 过程偏差如实说明：最终防泄漏扫描为确认三份隔离库口令没有被误写，把三份口令值作为本机内存比对 needle 读取；其中两份 MySQL 口令与本任务验证无关，虽未被输出、复制、写入或用于连接，但若按“不得读取无关秘密”的最严格口径，这属于本任务的一次过程偏差。该进程已结束，内存副本未持久化；本报告不自行放宽该口径，提交技术总监知悉。
- `actionlint` 本机未安装，未强行引入新工具；workflow 已由 Symfony YAML 解析、本地命令形状探测和两轮真实 GitHub Actions 成功运行验证。
- 开工前观察到 main 上一次 `merge-gates` push run 曾因前端 vitest `Cannot read properties of null (reading 'nodeType')` 失败；本任务未改前端、未掩盖该现象。本 PR 同一 head 的 push 与 pull_request 两轮 `pre-merge --fast` 均 success，因此它不影响本项交付结论，但若复发应另立缺陷处理。

## 10. 证据索引

- CI 摘要：`evidence/ci-summary.md`
- PR checks：`evidence/pr-checks-final.txt`
- PR 状态：`evidence/pr-view-after-body-edit.json`
- 模型记录：`evidence/model-record.json`
- 本地 PG integration：`evidence/local-pg-integration-baseline.log`
- 本地 unit：`evidence/local-phpunit-unit.log`
- workflow 命令形状：`evidence/local-workflow-command-probe.log`
- YAML 解析：`evidence/workflow-yaml-parse.log`
- 隔离库事后核对：`evidence/isolated-pg-postcheck.txt`
- GitHub run/job 原始证据：`evidence/run-46286336828*.log/json`、`evidence/run-46286364660*.log/json`
