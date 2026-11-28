# RESULT — rebase-pr114-main-1128

任务：把 PR #114（feat/runtime-context）接到当前 origin/main 并解冲突；只更新这张单，不合入。

## 关键事实

- 开工时 origin/main 头：`fb087f5d7a0bbcc7f09f950a3e99d25209a9acb7`（Merge PR #131）
  - 已含第 130 号单合并提交 `c5720f6137338588dc0521ae509e28491587eda4`（已用 `git merge-base --is-ancestor` 验证）
  - 注意：开工时主线已比任务描述更进一步——PR #131 也已合入主线；本次 merge 自然把它一并带入，属正常跟随主线，未改动 #131 的分支或文件（仅随主线继承其内容）。
- 开工时分支 `feat/runtime-context` 落后 main 31 个提交（任务预估约 28，实际 31）。
- 开工前查询 PR #114：state=OPEN，head 仍为 `08274d632e8a2b191b8597fa4b1de0fa3af02ee0`，无人提前接过。

## 做法

1. 在本任务目录新建独立 clone（`repo/`），未使用或污染任何共享工作树。
2. `git checkout feat/runtime-context`，执行 `git merge origin/main --no-edit`（普通 merge，非 rebase、非 force push、非 reset --hard、非 --no-verify）。
3. 普通 push：`git push origin feat/runtime-context`（08274d6..3fa67c2）。

## 冲突情况

**无冲突**。`git merge origin/main` 干净完成（`git ls-files -u` 为空，无 conflict marker），merge commit 由 git 自动生成，未做任何人工编辑，未借机加新功能、未改动插件信任根/签名/吊销相关文件。

## 本地检查结果（未启隔离测试库、未建库）

环境：独立 clone，`cd server && composer install`（仓库 AGENTS.md 规定的标准安装步骤，post-install 仅执行 sand-publish 发布前端源码，未建库未启库）。

| 检查 | 命令 | 结果 |
| --- | --- | --- |
| 单元测试 | `cd server && vendor/bin/phpunit --testsuite unit` | OK（779 tests, 7113 assertions，约 2.8s） |
| PHPStan | `cd server && vendor/bin/phpstan analyse` | [OK] No errors（588 文件） |
| 合并前快门禁 | `./tools/pre-merge.sh --fast` | 「全部门禁通过」（含再次跑单测 OK） |

说明：输出中的 `RuntimeException: boom` / `always` 为测试用例自身模拟异常路径的正常打印，不影响结果（PHPUnit 判定 OK）。

## 推送后 PR 状态（gh 复核）

- URL：https://github.com/supdger/sandadmin/pull/114
- state：**OPEN**（未合入、未关闭）
- head SHA：`3fa67c295c77e7531c77bdf7b6048aca40fae778`（merge commit，已含 c5720f6 与 fb087f5，均经 `git merge-base --is-ancestor` 验证）
- mergeable：MERGEABLE
- mergeStateStatus：UNSTABLE —— 推送时 GitHub 侧检查未全部落定；本结果**不代表主线慢档或 CI 已全部绿**，慢档双库矩阵未运行、未核验。

## 验收补记一：远端快档失败（2026-11-28 独立验收发现，本执行代理已只读复核确认）

推送后 GitHub 远端 `快档：pre-merge --fast` 两次运行均 **fail**（runs 46170734426 / 46170738818）：

- 失败点是前端 Vitest 未捕获异常：`TypeError: Cannot read properties of null (reading 'nodeType')`，日志注明源自 `src/components/common/IconPicker.test.tsx` 运行期间（Semi Tooltip 异步链，错误不一定抛在该文件内部）。
- 同次输出中 125 个 test files、536 个测试本身均 passed（2 skipped），但有 1 个 uncaught error 导致该 job 判 fail。
- 因此当前 `mergeStateStatus=UNSTABLE` 不只是「检查进行中」，而包含**已完成的失败检查**。同批其他 job（phpstan、phpunit、security-regression、dependency-audit）均 pass。
- 远端该 job 与本地 `tools/pre-merge.sh --fast` 名义上是同一套门禁；本地跑过、远端失败，说明该 uncaught error 与时序/环境相关（异步链竞态），属需要在合入前处理的远端快门禁失败，不能凭本地通过视为已绿。
- 这**不影响本地三项检查已如实通过**的事实记录；但 **PR 合入前需要重跑或处理该远端快档失败**。不得写成主线慢档或全部 CI 已绿——慢档双库矩阵始终未运行、未核验。

## 验收补记二：本地 clone 工作树脏状态（2026-11-28 独立验收发现，本执行代理已只读复核确认）

验收时发现本任务 clone（`repo/`）工作树存在未推送的脏状态：`M server/webman`、`M server/windows.php`。只读 diff 复核确认：两处均删除了 `require_once __DIR__ . '/support/gssencmode.php';` 片段及其注释（libpq GSSAPI 默认关闭注入），原因是 `composer install` 过程中 webman/console、webman-framework 的 skeleton 发布覆盖了这两个入口文件（文件内注释本身已预警「composer install 会按骨架覆盖本文件」）。

- 该脏状态**未进入任何提交**：merge commit 与推送的 head `3fa67c295c77e7531c77bdf7b6048aca40fae778` 中这两个文件与主线一致，pushed head 不受此脏状态影响（推送内容只含 merge 的已提交树）。
- 本地三项检查是在带该脏状态的工作树上跑过的；验收方在临时 exact-head 副本恢复这两个文件后复跑三项检查均通过，结论不受影响。
- 如实补记此 clone 卫生事实：本 clone 的工作树不等于 pushed head 的干净检出，后续若复用本 clone 需注意。本次不修改、不清理该工作树（保持验收现场）。

## 边界声明

- 未合入 PR #114 或任何其他单；未关闭该单。
- 未发布、未出生产包、未部署。
- 未启本机隔离测试库、未建库；未跑集成测试套件。
- 未做 12j/12k。
- 未改 PR #115/#127/#128/#131 的分支；未改 e2e 允许失败登记。
- 未使用 rebase / force push / reset --hard / --no-verify。
- 推送前后各查一次 PR state，两次均为 OPEN。

## 阻塞

无。
