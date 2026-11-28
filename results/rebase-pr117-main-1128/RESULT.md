# PR117 接 main 执行结果

## 1. 执行信息

- 执行时间：2026-11-28 约 11:20–11:30 PST（本机时间）。
- 执行者/档案：`dv-implementer`（SWE-2.1 High）。
- `model.txt` 确认：文件内容为精确一行 `swe-2-1-high`（含行尾换行；Python 读取为 `'swe-2-1-high\n'`），无需修改。
- 仓库/工作树路径：`/Users/supdger/agent-work/assistant/rebase-pr117-main-1128/repo`。
  - 这是本任务新建的全新隔离克隆（直接从 `https://github.com/supdger/sandadmin.git` clone），不是既有并行作业的 checkout/worktree。
  - 按谨慎要求未删除；路径保留如上。
- 已读入口与流程约束：仓库根 `AGENTS.md`、`.agents/skills/` 四个入口 skill、`sandadmin1x-ai-loop/references/delivery-loop.md`、`/Users/supdger/agent-work/grokbot/devin-queue/命名与注释规范.md`（v2）、`~/.shared-skills/php-aot-coding/`（交付前补读；本次 PHP 适配只是按 main 既有 `RequestContextStore` 类型化接口调整调用与测试，未引入动态调用、变量变量、顶层初始化或共享可变请求态）。

## 2. 开工时基线核实

`git fetch origin` 退出码 0。

- 开工时 `origin/main` 完整 SHA：`1cd67b2a478c426346f1ac4bc55e5c5b32435717`。
- 验证第 132 号合并提交在主线：
  - 命令：`git merge-base --is-ancestor 1cd67b2a478c426346f1ac4bc55e5c5b32435717 origin/main`
  - 结果：退出码 0，输出记录为 `ancestor=yes`。
- PR117 开工时状态（`gh pr view 117 --repo supdger/sandadmin --json ...`，原文在 `pr117-before.json`）：
  - URL：`https://github.com/supdger/sandadmin/pull/117`
  - state：`OPEN`
  - title：`feat(http): 统一出站 HTTP 客户端与 SSRF/超时/追踪门禁（M-10）`
  - base/head：`main` / `feat/outbound-http`
  - head SHA：`41670cdde28ff96284709c47eb1ddf7e649785c5`
  - mergeable：`CONFLICTING`
  - mergeStateStatus：`DIRTY`
  - mergedAt：`null`
- 分支差异核实：
  - `git rev-list --left-right --count origin/feat/outbound-http...origin/main` 输出：`2	40`
  - 即分支相对 `origin/main` 超前 2、落后 40；与任务描述一致。
- 远端分支未被他人先行更新：推送前再次 fetch 后 `origin/feat/outbound-http` 仍为 `41670cdde28ff96284709c47eb1ddf7e649785c5`，`origin/main` 仍为 `1cd67b2a478c426346f1ac4bc55e5c5b32435717`。

## 3. 合并与冲突处理

执行：`git checkout -b feat/outbound-http origin/feat/outbound-http`，随后 `git merge origin/main`。

- merge 初次退出码：1。
- 文本冲突文件清单：仅 `tools/pre-merge.sh`。
- 冲突原因与解法：
  - PR 分支在旧版 `tools/pre-merge.sh` 中新增了 `server/tests/security/scan-outbound-http.php` 快档门禁；
  - `origin/main` 已把该脚本重构成快/慢档、逐项累计失败的合并门禁，并新增输入输出禁令、strict types、deptrac、命名、基线、前端等检查；
  - 解法保留两边意图：采用 main 的重构后脚本结构与全部既有门禁，在「输入输出三条禁令扫描」之后、「dev-only 引用门禁」之前插入分支的「出站 HTTP 原语扫描」；同步在用法注释中列出该扫描，并把后续步骤编号顺延。未做额外规则化改造或重构。
  - 解决后 `bash -n tools/pre-merge.sh` 退出码 0；单独跑 `cd server && php tests/security/scan-outbound-http.php` 退出码 0，输出 `PASS 出站原语仅出现在豁免目录：src/Infra/Http/`。
- merge commit：`a5d3ba28469893aa7465e19982f70482fbedcf6e`
  - 父提交：`41670cdde28ff96284709c47eb1ddf7e649785c5` 与 `1cd67b2a478c426346f1ac4bc55e5c5b32435717`。
  - 未使用 `--no-verify`；未使用临时 `-c user.name/-c user.email`（本机已有可用身份，提交未因身份缺失失败）。

### 合并后必要的语义适配

首次 `vendor/bin/phpunit --testsuite unit` 出现 1 个错误：`RequestTraceResolverTest::testRequestContextStorePreferredOverHeader` 仍按旧 `RequestContextStore::set($request, ...)` / `get($request)` 形状调用，而 main 已把 `RequestContextStore` 改成请求作用域的 `set(RequestContext)` / `get()`。

为保留 main 的「请求作用域上下文」意图和 PR 的「trace/request id 优先复用 RequestContextStore」意图，做了最小适配并单独提交：

- commit：`9acac4c00fa26a2e287647616cd10f6ad096b83a`（`fix(http): 适配请求上下文作用域存取`）
- 文件：
  - `server/src/Infra/Http/RequestTraceResolver.php`：改为从无参 `RequestContextStore::get()` 读当前请求上下文；
  - `server/tests/Unit/Infra/Http/RequestTraceResolverTest.php`：测试用 `Webman\Context::reset/destroy` 模拟请求作用域，`clear()` 后验证回落 `x-request-id`。
- 这不是新功能，也不是额外规则改造；只是合并后两边接口语义冲突的最小接续。

## 4. 本地检查证据

依赖准备：隔离克隆内最初无 `server/vendor`。已在该隔离克隆执行 `cd server && COMPOSER_NO_INTERACTION=1 composer install --no-progress --prefer-dist`，退出码 0。Composer 输出有既有 `Class support\Plugin is not autoloadable, can not call post-package-install script` 警告；安装与 `sand:publish` 最终完成。`sand:publish` 曾按骨架覆盖 tracked 文件 `server/webman`、`server/windows.php`，已用 `git restore -- server/webman server/windows.php` 恢复，最终工作树干净；未用 `reset --hard`。

| 检查 | 命令 | 退出码 | 结果摘要 |
| --- | --- | ---: | --- |
| PHPUnit Unit | `cd server && vendor/bin/phpunit --testsuite unit` | 0 | `OK (872 tests, 7363 assertions)`；日志 `phpunit-unit-final.log` |
| PHPStan | `cd server && vendor/bin/phpstan analyse --no-progress` | 0 | `[OK] No errors`；日志 `phpstan.log` |
| 快速合并门禁 | `tools/pre-merge.sh --fast` | 0 | 末尾输出 `全部门禁通过`；日志 `pre-merge-fast.log` |

`tools/pre-merge.sh --fast` 内关键结果：

- 契约一致性：`PASS 产物与契约源一致`
- 危险函数扫描：PASS
- 输入输出三条禁令扫描：PASS
- 出站 HTTP 原语扫描：`PASS 出站原语仅出现在豁免目录：src/Infra/Http/`
- dev-only 引用门禁：PASS
- PHPStan：`[OK] No errors`
- 前端 Vitest：125 个测试文件通过，536 通过、2 skipped
- PHPUnit unit：`OK (872 tests, 7363 assertions)`

未跑项及原因：

- 未跑 `tools/pre-merge.sh --full`、Integration 套件、MySQL/PG 慢档矩阵：这些需要外部/隔离测试数据库；本任务明确禁止启动本机隔离测试库或建库。
- 未跑 e2e/慢档；不声称 mysql-8.4、e2e 或主线慢档全部绿。
- GitHub Checks 只做了只读观察，未等待其全部完成。

## 5. 命名规范自查

使用任务指定脚本 `/Users/supdger/agent-work/grokbot/devin-queue/naming_check.py`，以 `git diff -U0 origin/main...HEAD > ../branch-diff.patch` 为输入：

| 项 | 命令要点 | 退出码 | 结果 |
| --- | --- | ---: | --- |
| code | `naming_check.py code --allow naming-allow.txt --diff ../branch-diff.patch` | 0 | 无输出、无 FAIL/WARN；日志 `naming-code.log` |
| notes | `naming_check.py notes --diff ../branch-diff.patch` | 0 | 仅 INFO：PHP 注释占比 7.0%（128/1822）；无 FAIL/WARN；日志 `naming-notes.log` |
| terms | `naming_check.py terms tools/naming-terms.tsv --allow naming-allow.txt --diff ../branch-diff.patch` | 0 | 无输出、无 FAIL/WARN；日志 `naming-terms.log` |
| sql | 未执行文件级 sql 检查 | 不适用 | `git diff --name-only --diff-filter=AM origin/main...HEAD -- 'server/database/migrations/*.sql'` 数量为 0，本分支无新增/改动迁移 |

此外，`tools/pre-merge.sh --fast` 内置命名自查与基线只减不增也已通过。

## 6. 推送与 PR117 终态

推送前远端未变；执行普通推送：

- 命令：`git push origin feat/outbound-http`
- 退出码：0
- 输出：`41670cd..9acac4c  feat/outbound-http -> feat/outbound-http`
- 未 force push。

推送后核实：

- `origin/feat/outbound-http`：`9acac4c00fa26a2e287647616cd10f6ad096b83a`
- 本地 HEAD：`9acac4c00fa26a2e287647616cd10f6ad096b83a`
- `git rev-list --left-right --count origin/feat/outbound-http...origin/main`：`4	0`
- `git merge-base --is-ancestor origin/main origin/feat/outbound-http`：退出码 0（main 已是分支祖先）
- PR117 状态（完整 JSON 在 `pr117-after.json`）：
  - URL：`https://github.com/supdger/sandadmin/pull/117`
  - state：`OPEN`
  - mergedAt：`null`（即未 merged）
  - head SHA：`9acac4c00fa26a2e287647616cd10f6ad096b83a`
  - mergeable：`MERGEABLE`
  - mergeStateStatus：`UNSTABLE`
- `UNSTABLE` 是当时 GitHub Checks 仍有 pending 的状态快照，不是本地检查失败结论。2026-11-28 约 11:32 PST 的 `gh pr checks 117` 快照（`pr117-checks.txt`）显示：`dependency-audit`、`phpstan`、`phpunit`、`security-regression` 已 pass；`快档：pre-merge --fast` 仍 pending。未把这些写成全部绿。

## 7. 明确未做事项

- 未合入 PR117，未关闭任何 PR，未新开重复 PR。
- 未发布、未出生产包、未部署。
- 未启动本机隔离测试库，未建库，未执行数据库迁移。
- 未 rebase，未 force push，未 `reset --hard`，未使用 `--no-verify`。
- 未修改 git config。
- 未改 `feat/graceful-drain`、`feat/graceful-drain-1128`、`feat/route-permission-gate` 或任何并行作业工作树；未打断其他作业。
- 未做 12k、第 128 号后续。
- 未改 mysql-8.4、e2e 已登记允许失败口径。
- 未声称主线慢档全部绿。

## 8. 证据文件

均位于 `/Users/supdger/agent-work/assistant/rebase-pr117-main-1128/`：

- `pr117-before.json`、`pr117-after.json`、`pr117-checks.txt`
- `merge-attempt.log`、`merge-commit.log`、`integration-fix-commit.log`、`push.log`
- `composer-install.log`
- `phpunit-unit.log`（合并后首次失败证据）、`phpunit-trace-test.log`、`phpunit-unit-final.log`
- `phpstan.log`、`pre-merge-fast.log`
- `naming-code.log`、`naming-notes.log`、`naming-terms.log`、`branch-diff.patch`
- `merge-context/pre-merge.base.sh`、`merge-context/pre-merge.ours.sh`、`merge-context/pre-merge.theirs.sh`
