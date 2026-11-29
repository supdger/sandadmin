# PR #123 接主线执行结果

## 最终结果摘要（以第二次 push 后验证为准）

- PR：<https://github.com/supdger/sandadmin/pull/123>
- 分支：`docs/skill-totp-mysql-1128`
- 最终远端分支头：`4942974fc78c696d264a124eb2bbc6488748356f`
- 最终收口 `origin/main`：`2d20a9a059d6bc267db8390da2d708797790e47c`（PR #122 merge commit）
- 最终 `origin/main` 已是分支头祖先：是
- 最终 GitHub compare `main...docs/skill-totp-mysql-1128`：status=`ahead`，`ahead_by=3`，`behind_by=0`
- PR 最终状态：`OPEN`，未合并、未关闭，`mergeable=MERGEABLE`
- CI 快档重跑最终状态：两个 `merge-gates` fast run（push/pull_request）均为 `success`；这只表示快档重跑通过，不表示全量/慢档通过
- 第二轮 merge 无冲突；未 rebase、未 force push、未 `reset --hard`、未使用 `--no-verify`
- 未启隔离测试库、未建库、未发布、未出生产包、未部署

## 任务与范围

- 任务目录：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/`
- 全新 clone 工作树：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/sandadmin/`
- 仓库：`https://github.com/supdger/sandadmin`
- `model.txt` 已修正为精确内容：`swe-2-1-high`（无尾随换行）
- 未复用旧工作树；未触碰 `/Users/code/project/sandadmin`、`/Users/code/test/sandadmin`。

## 第一轮：接含 PR #133 的主线

### 开工时核对

- 重新 `git fetch origin --prune` 后，第一轮开工时 `origin/main` SHA：`f6c4dc104bf4ab14fdf15fec2d4d54fb6166ef07`。
- 登记的 PR #133 合并提交 `53f9044a51e370b37d250c2805e942ecdb497531` 是该 `origin/main` 的祖先：是（`git merge-base --is-ancestor` 通过）。
- 第一轮开工时 PR #123：
  - state：`OPEN`
  - URL：<https://github.com/supdger/sandadmin/pull/123>
  - head SHA：`e4d5a013ffabee5e0c0f34ed85ada99cc73d1072`
  - 分支：`docs/skill-totp-mysql-1128`
  - base：`main`
  - draft：false
- 第一轮开工时 GitHub compare `main...docs/skill-totp-mysql-1128`：`ahead_by=1`、`behind_by=73`、status=`diverged`。

### 第一轮 merge 与冲突处理

- 按远端最新头 `e4d5a013ffabee5e0c0f34ed85ada99cc73d1072` checkout 现有分支。
- 执行普通合并：`git merge --no-edit origin/main`。
- 合并结果：成功，使用 ort 策略自动合并；没有发生冲突，没有手工改冲突文件，也没有改实现代码。
- 第一轮合并提交：`1cb9afd42920b94786b987742d5bcedd0a0cdc22`
  - parents：`e4d5a013ffabee5e0c0f34ed85ada99cc73d1072` + `f6c4dc104bf4ab14fdf15fec2d4d54fb6166ef07`
  - subject：`Merge remote-tracking branch 'origin/main' into docs/skill-totp-mysql-1128`

### 第一轮依赖与本地检查

依赖安装：

1. `cd server && composer install --no-interaction`
   - 退出码：0
   - 摘要：按 lock 安装 158 个包；`sand:publish` 发布插件运行文件。Composer 过程中重复输出 `Class support\Plugin is not autoloadable, can not call post-package-install script` 警告，但命令最终退出 0。
   - 该发布过程曾把工作树中的 `server/webman`、`server/windows.php` 覆盖为骨架内容；已用 `git restore --source=HEAD -- server/webman server/windows.php` 恢复到本分支 HEAD，未把这类依赖安装副作用带入提交。推送前工作树无 tracked diff。

第一轮本地检查（在第一轮合并后 HEAD `1cb9afd42920b94786b987742d5bcedd0a0cdc22` 上运行）：

1. `cd server && vendor/bin/phpunit --testsuite unit`
   - 退出码：0
   - 摘要：`OK (953 tests, 7590 assertions)`
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/phpunit-unit.log`

2. `cd server && vendor/bin/phpstan analyse --memory-limit=1G`
   - 退出码：0
   - 摘要：`[OK] No errors`
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/phpstan.log`

3. `tools/pre-merge.sh --fast`
   - 退出码：0
   - 摘要：快档最终输出 `全部门禁通过`
   - 前端 vitest 摘要：125 个 test files passed；536 passed、2 skipped（总计 538）。
   - 快档内 PHPUnit unit 摘要：`OK (953 tests, 7590 assertions)`。
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/pre-merge-fast.log`

### 第一轮 push 与当时验证

- push 前再次 fetch，`origin/main` 仍为 `f6c4dc104bf4ab14fdf15fec2d4d54fb6166ef07`，且已是第一轮分支头祖先，无需第二次 merge。
- 推送命令：`git push origin docs/skill-totp-mysql-1128`
- 推送结果：成功，普通 push；远端更新 `e4d5a01..1cb9afd`。
- push 时间：2026-11-28 18:26:02–18:26:04 PT（2026-11-29T02:26:02Z–02:26:04Z）。
- 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/push.log`
- 第一轮 push 后当时验证：`origin/main=f6c4dc104bf4ab14fdf15fec2d4d54fb6166ef07`，分支头 `1cb9afd42920b94786b987742d5bcedd0a0cdc22`，compare `ahead_by=2`、`behind_by=0`、status=`ahead`。

## 第一轮后主线变化与第二轮原因

- 第一轮 push 后，主线因 PR #122 合并继续前进。
- 第二轮复核时：`origin/main=2d20a9a059d6bc267db8390da2d708797790e47c`，远端分支仍为 `1cb9afd42920b94786b987742d5bcedd0a0cdc22`。
- 第二轮 merge 前 GitHub compare 已变为：`ahead_by=2`、`behind_by=4`、status=`diverged`，不满足“收口时最新主线尖已是祖先且 behind=0”。
- 因此按用户要求在同一工作树进行第二轮接主线。

## 第二轮：接含 PR #122 的最新主线

### 第二轮 fetch 与核对

- 第二轮 `git fetch origin --prune` 后，`origin/main`：`2d20a9a059d6bc267db8390da2d708797790e47c`。
- 该提交 subject：`Merge pull request #122 from supdger/fix/log-retention`。
- 该提交 parents：`f6c4dc104bf4ab14fdf15fec2d4d54fb6166ef07` + `ef41507ee9362cde7c215fe9ccee278c4b2ba5e3`。
- PR #133 登记合并提交 `53f9044a51e370b37d250c2805e942ecdb497531` 仍是该 `origin/main` 的祖先：是。
- PR #122 主线侧新增提交包括：
  - `6e39287 fix(log): 安全日志留存下限改为 6 个自然月折 184 天，maxFiles 对齐天数 +1（X5）`
  - `6fa7087 merge(main): 接入含 #133 的主线，保留安全日志 184 天下限`
  - `ef41507 merge(main): 接入含 #126 的主线，保留安全日志 184 天下限`
  - `2d20a9a Merge pull request #122 from supdger/fix/log-retention`
- 第二轮开始时本地分支头与远端分支头一致：`1cb9afd42920b94786b987742d5bcedd0a0cdc22`。
- 第二轮开始时最新 `origin/main` 不是分支头祖先。

### 第二轮 merge 与冲突处理

- 执行普通合并：`git merge --no-edit origin/main`。
- 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/merge-round2.log`
- 退出码：0
- 合并结果：成功，使用 ort 策略自动合并；没有发生冲突，没有手工改冲突文件。
- 第二轮合并提交：`4942974fc78c696d264a124eb2bbc6488748356f`
  - parents：`1cb9afd42920b94786b987742d5bcedd0a0cdc22` + `2d20a9a059d6bc267db8390da2d708797790e47c`
  - subject：`Merge remote-tracking branch 'origin/main' into docs/skill-totp-mysql-1128`
  - commit time：2026-11-28T18:32:26-08:00
- 主线带入的 PR #122 文件：`server/app/bootstrap/LogRetentionGuard.php`、`server/config/bootstrap.php`、`server/config/log.php`、`server/src/Infra/Log/LogRetentionPolicy.php`、`server/tests/Unit/App/LogRetentionGuardTest.php`、`server/tests/Unit/Infra/Log/LogRetentionPolicyTest.php`。
- PR #122 实现意图保留证据：合并后 `server/config/log.php` 与 `server/src/Infra/Log/LogRetentionPolicy.php` 明确保留 security 类下限 6 个自然月折 184 天；`server/config/log.php` 中 security `maxFiles` 为 185（天数 184 + 1）；单元输出也出现 `security 类下限 184 天（6 个自然月）`。
- PR #123 的双因素/MySQL 8.4 文档口径仍保留：第二轮后相对最终 main 的 diff 仍包含原 PR123 的 8 个 skill/docs 文件：`.agents/skills/COVERAGE.md`、`.agents/skills/sandadmin1x-ai-loop/references/delivery-loop.md`、`.agents/skills/sandadmin1x-backend/SKILL.md`、`.agents/skills/sandadmin1x-backend/references/database.md`、`.agents/skills/sandadmin1x-backend/references/security-auth.md`、`.agents/skills/sandadmin1x-design-standard/SKILL.md`、`.agents/skills/sandadmin1x-frontend/references/permission-ui.md`、`.agents/skills/sandadmin1x-plugin/SKILL.md`。
- 未改实现代码、未改已定口径、未扩大范围。

### 第二轮本地检查

均在第二轮合并后 HEAD `4942974fc78c696d264a124eb2bbc6488748356f` 上运行；未启隔离测试库、未建库。

1. `cd server && vendor/bin/phpunit --testsuite unit`
   - 退出码：0
   - 摘要：`OK (956 tests, 7749 assertions)`
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/phpunit-unit-round2.log`
   - exit 文件：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/phpunit-unit-round2.exit`
   - 说明：这只是本地 PHPUnit `unit` 套件，不冒充 CI 的完整 phpunit（unit+contract）套件。

2. `cd server && vendor/bin/phpstan analyse --memory-limit=1G`
   - 退出码：0
   - 摘要：`[OK] No errors`
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/phpstan-round2.log`
   - exit 文件：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/phpstan-round2.exit`

3. `tools/pre-merge.sh --fast`
   - 退出码：0
   - 摘要：快档最终输出 `全部门禁通过`
   - 关键子项摘要：PHP 语法、模块测试目录、契约一致性、路由权限门禁、危险函数扫描、输入输出禁令扫描、出站 HTTP 原语扫描、dev-only 引用门禁、TypePHP diff 扫描、strict types、PHPStan、deptrac、命名自查、基线只减不增、前端 install/typecheck/eslint/vitest、PHPUnit unit 均通过。
   - 前端 vitest 摘要：125 个 test files passed；536 passed、2 skipped（总计 538）。
   - 快档内 PHPUnit unit 摘要：`OK (956 tests, 7749 assertions)`。
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/pre-merge-fast-round2.log`
   - exit 文件：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/pre-merge-fast-round2.exit`
   - 说明：这只是仓库 `--fast` 快档；未运行 `--full` 慢档，未运行依赖数据库的完整/集成矩阵，也未声称主线慢档已经全部绿。

未运行项及原因：

- 未运行 `tools/pre-merge.sh --full`、完整 `vendor/bin/phpunit`（含 contract/integration 数据库相关套件）、mysql-8.4 或 e2e 慢档；原因是任务明确禁止启本机隔离测试库、建库，且只授权本地快档/本地检查。
- 未做生产构建、发布包或部署；本任务无此授权且明确禁止。

### 第二轮 push 前复核与推送

- 第二轮检查后、push 前再次 `git fetch origin --prune`。
- push 前 `origin/main` 仍为：`2d20a9a059d6bc267db8390da2d708797790e47c`。
- 当时最新 `origin/main` 已是本地分支头 `4942974fc78c696d264a124eb2bbc6488748356f` 的祖先：是，因此无需第三轮 merge，也未重跑检查。
- 推送命令：`git push origin docs/skill-totp-mysql-1128`
- 推送结果：成功，普通 push；远端更新 `1cb9afd..4942974`。
- push 时间：2026-11-28 18:34:27–18:34:30 PT（2026-11-29T02:34:27Z–02:34:30Z）。
- 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/push-round2.log`
- exit 文件：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/push-round2.exit`
- 只推送了 `docs/skill-totp-mysql-1128`，未推其他分支。

## 第二次 push 后最终验证

再次 fetch 并使用 GitHub API 核验：

- 最终 `origin/main` SHA：`2d20a9a059d6bc267db8390da2d708797790e47c`
- PR #133 登记合并提交 `53f9044a51e370b37d250c2805e942ecdb497531` 仍是最终 `origin/main` 的祖先：是
- 最终远端分支头：`4942974fc78c696d264a124eb2bbc6488748356f`
- 最终 `origin/main` 是否已是更新后分支头祖先：是
- 最终 GitHub compare `main...docs/skill-totp-mysql-1128`：
  - status：`ahead`
  - ahead_by：3
  - behind_by：0
  - merge_base：`2d20a9a059d6bc267db8390da2d708797790e47c`
  - head：`4942974fc78c696d264a124eb2bbc6488748356f`
- 本地分支与远端分支一致，工作树无 tracked diff。

最终 PR 状态：

- URL：<https://github.com/supdger/sandadmin/pull/123>
- state：`OPEN`
- headRefOid：`4942974fc78c696d264a124eb2bbc6488748356f`
- mergeable：`MERGEABLE`
- mergedAt：null
- closedAt：null

## CI 快档 IconPicker 偶发 TypeError 与重跑

### 原始失败证据

独立验收发现最终头 `4942974fc78c696d264a124eb2bbc6488748356f` 的两个 CI 快档 check 失败。已先用 GitHub CLI 保存原始失败日志，再触发重跑：

1. run `46216454179`（push 事件），原失败 job `141201569873`
   - 原始日志：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-original-46216454179-job141201569873.log`
   - 原始结论：`failure`
   - 日志包含 `Vitest caught 1 unhandled error during the test run` 与 `TypeError: Cannot read properties of null (reading 'nodeType')`。
   - 堆栈命中 Semi Tooltip 链路：`isElement`、`Object.getTriggerNode`、`Object.getTriggerBounding`、`Tooltip.calcPosition`。
   - 测试汇总仍显示 125 个 test files passed、536 passed / 2 skipped，但 1 个 unhandled error 使 vitest/FAST 失败。
   - 注意：该 push run 的原始日志把来源文件标为 `src/pages/org/depts/DeptsPage.test.tsx`，不是 `IconPicker.test.tsx`；这与独立验收摘要“两个均为 IconPicker”的表述不完全一致。两份原始日志的共同点是同一类 Semi Tooltip `nodeType` unhandled error，本文以原始日志为准如实记录。

2. run `46216459257`（pull_request 事件），原失败 job `141201586156`
   - 原始日志：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-original-46216459257-job141201586156.log`
   - 原始结论：`failure`
   - 日志包含同一 `TypeError: Cannot read properties of null (reading 'nodeType')`，堆栈同样命中 `isElement/getTriggerNode/getTriggerBounding/calcPosition`。
   - 日志明确：`This error originated in "src/components/common/IconPicker.test.tsx" test file`。
   - 测试汇总仍显示 125 个 test files passed、536 passed / 2 skipped，但 1 个 unhandled error 使 vitest/FAST 失败。

### 重跑触发

按用户要求只重跑两个失败 fast run 的 failed jobs，不改代码、不另开修复单、不改 workflow、不重跑无关 slow/full 档：

1. `gh run rerun --repo supdger/sandadmin 46216454179 --failed`
   - 触发时间：2026-11-29T02:41:34Z–02:41:36Z
   - 退出码：0
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-rerun-trigger-46216454179.log` 与 `.exit`

2. `gh run rerun --repo supdger/sandadmin 46216459257 --failed`
   - 触发时间：2026-11-29T02:41:36Z–02:41:38Z
   - 退出码：0
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-rerun-trigger-46216459257.log` 与 `.exit`

轮询证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-rerun-watch.log`；两个 run 均在 2026-11-29T02:46:08Z 前完成。

### 重跑最终状态

1. run `46216454179`（push）
   - 重跑后 fast job：`141203254957`
   - run status/conclusion：`completed/success`
   - fast job conclusion：`success`
   - 完成时间：`2026-11-29T02:45:56Z`
   - 日志摘要：`src/components/common/IconPicker.test.tsx` 自身 4 tests passed；vitest 125 个 test files passed、536 passed / 2 skipped；fast 末尾输出 `全部门禁通过`；未再出现 `unhandled error` 或 `nodeType` TypeError。
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-rerun-46216454179.log` 与 `.exit`

2. run `46216459257`（pull_request）
   - 重跑后 fast job：`141203264460`
   - run status/conclusion：`completed/success`
   - fast job conclusion：`success`
   - 完成时间：`2026-11-29T02:46:06Z`
   - 日志摘要：`src/components/common/IconPicker.test.tsx` 自身 4 tests passed；vitest 125 个 test files passed、536 passed / 2 skipped；fast 末尾输出 `全部门禁通过`；未再出现 `unhandled error` 或 `nodeType` TypeError。
   - 证据：`/Users/supdger/agent-work/assistant/rebase-pr123-after-133-1128/ci-fast-rerun-46216459257.log` 与 `.exit`

`gh pr checks 123` 最终可见检查摘要：`dependency-audit` 两项 pass、`phpstan` 两项 pass、`phpunit` 两项 pass、`security-regression` 两项 pass、`快档：pre-merge --fast（本地同一套门禁）` 两项 pass。这里只说明这些已触发 check 的当前结果；不表示 slow/full、mysql-8.4、e2e 或全量矩阵已经通过。

### 重跑后主线与 PR 状态复核

- 复核时 `origin/main` 仍为：`2d20a9a059d6bc267db8390da2d708797790e47c`，未再次前进。
- 远端分支头仍为：`4942974fc78c696d264a124eb2bbc6488748356f`。
- `origin/main` 仍是分支头祖先：是。
- GitHub compare `main...docs/skill-totp-mysql-1128`：status=`ahead`，`ahead_by=3`，`behind_by=0`。
- PR #123：state=`OPEN`，head=`4942974fc78c696d264a124eb2bbc6488748356f`，mergedAt=null，closedAt=null，`mergeable=MERGEABLE`。
- 本轮只触发 CI 重跑并更新任务目录 RESULT/证据文件；未提交、未推送、未合并、未关闭、未发布、未部署、未启隔离库/建库。

## 边界确认

- PR #123 仍未合并、未关闭。
- 未新开重复 PR。
- 未发布、未出生产包、未部署。
- 未启本机隔离测试库、未建库。
- 未 rebase、未 force push、未 `reset --hard`、未使用 `--no-verify`。
- 未改实现代码；本分支独有内容仍是原文档/skill 口径提交，两轮 merge 只接入主线。
- 未做 PR128 后续、未进 PR121、未开工 PR120、未动 PR95/96/79、未接或重开 PR127、未做仓库设置项。
- 未打断或修改 `rebase-pr128-after-133-1128` 作业。
- 未把主线慢档写成已经全部绿；未把本地 unit 数字冒充 CI 全套。
