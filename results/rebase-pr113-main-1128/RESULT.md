# PR #113 接线结果（feat/route-permission-gate ← origin/main）

## 结论

- 已把 `origin/main` 合并进 `feat/route-permission-gate`，并普通 push 到原分支；未 rebase、未 force push、未 `reset --hard`、未 `--no-verify`。
- PR #113 仍 OPEN，未 merged、未 closed；未新开重复 PR，未合入任何 PR。
- 本地合并提交 / 推送后分支头：`b6fe43e90d67dca5b68525df55f5c5026a992118`。
- 重要未决语义冲突：`/health/live` 与新增路由权限门禁的 public 口径互相冲突，本地 `tools/pre-merge.sh --fast` 因这一点退出 1。未擅自改健康探针行为，也未擅自放宽门禁。

## 开工基线

- 仓库：`https://github.com/supdger/sandadmin`
- PR #113：`https://github.com/supdger/sandadmin/pull/113`
- 开工时 `origin/main`：`1cd67b2a478c426346f1ac4bc55e5c5b32435717`
  - 该 SHA 本身就是第 132 号单合并提交；`git log -1` subject 为 `Merge pull request #132 from supdger/feat/systemd-selfheal`，parents 为 `7d747a2fe66246c7f2523d872207b56cf1b013c7 6809cdff99e2291a86d0afa362504f093cca0e91`。
  - `git merge-base --is-ancestor 1cd67b2a478c426346f1ac4bc55e5c5b32435717 origin/main` 结果为 yes。
- 开工时 `origin/feat/route-permission-gate`：`7e70541d600de2f704b3f838b49146a39805ae4c`，与派发预期一致；因此没有发现别人已先行接线，未覆盖别人工作。
- 开工时 `gh pr view 113`：`state=OPEN`、`headRefOid=7e70541d600de2f704b3f838b49146a39805ae4c`、`mergeable=CONFLICTING`、`mergedAt=null`、`closedAt=null`。
- `model.txt` 已核对为 `swe-2-1-high`。

## 合并与冲突处理

执行：`git merge origin/main`。发生 2 个文本冲突：

1. `tools/dev-only-paths.txt`
   - 两边都在 `rm tools/check-dev-refs.php` 后新增开发期工具剔除项。
   - 解法是保留两边意图：同时保留分支新增的 `rm tools/check-route-permission.php` 与主线新增的 `rm tools/check-no-dev-login.php`；未删除其他主线新增剔除项。

2. `tools/pre-merge.sh`
   - 主线已把脚本重写为快/慢档门禁编排；分支在旧结构中加入 `check-route-permission.php`。
   - 解法是采用主线新脚本结构，并把路由权限门禁按分支原意图插回快档、放在契约一致性之后、危险函数扫描之前；同步更新脚本头部快档说明和步骤编号。未改门禁逻辑本身，未新增其他功能。

合并提交：`b6fe43e90d67dca5b68525df55f5c5026a992118`，parents：`7e70541d600de2f704b3f838b49146a39805ae4c 1cd67b2a478c426346f1ac4bc55e5c5b32435717`。

推送后相对 `origin/main` 的 PR 分支差异文件仅为既有 PR 内容和上述接线结果：

- `server/docs/module-tests.md`
- `server/tests/Unit/Module/Lifecycle/LifecycleIdorTest.php`
- `tools/check-route-permission.php`
- `tools/dev-only-paths.txt`
- `tools/pre-merge.sh`

## 本地检查证据

依赖准备：初始缺 `server/vendor`；按仓库常规执行 `cd server && composer install --no-interaction --prefer-dist`，exit 0。安装过程中 Composer 多次输出 `Class support\Plugin is not autoloadable, can not call post-package-install script`，但最终 autoload 生成与 `sand:publish` 完成。`sand:publish` 曾按骨架覆盖 `server/webman`、`server/windows.php` 工作树内容，已立即恢复为索引中的仓内版本；提交前确认无 unstaged/untracked 残留。

已运行：

1. `bash -n tools/pre-merge.sh`
   - 通过。

2. `php -l tools/check-route-permission.php`
   - 通过：`No syntax errors detected`。

3. `cd server && vendor/bin/phpunit --testsuite unit`
   - exit 0。
   - 结果：`OK (815 tests, 7197 assertions)`。
   - 日志：`/Users/supdger/agent-work/assistant/rebase-pr113-main-1128/logs/phpunit-unit.log`。

4. `cd server && vendor/bin/phpstan analyse --no-progress`
   - exit 0。
   - 结果：`[OK] No errors`。
   - 日志：`/Users/supdger/agent-work/assistant/rebase-pr113-main-1128/logs/phpstan.log`。

5. `tools/pre-merge.sh --fast`
   - exit 1。
   - 日志：`/Users/supdger/agent-work/assistant/rebase-pr113-main-1128/logs/pre-merge-fast.log`。
   - 除路由权限门禁外，本次快档其余已执行步骤未出现 FAIL：PHP 语法、模块测试目录、契约一致性、危险函数扫描、输入输出三条禁令、dev-only 引用、TypePHP diff、strict types、PHPStan、deptrac、命名自查、基线只减不增、前端 install/typecheck/eslint/vitest、PHPUnit unit。前端 vitest 为 `125 passed` 测试文件、`536 passed | 2 skipped`；PHPUnit unit 同为 `OK (815 tests, 7197 assertions)`。
   - 唯一 FAIL：

     ```text
     FAIL 契约 get /health/live（healthLive）: x-permission=public（须自带门禁证据），但 handler Sandadmin\Http\HealthController::live 可达代码中未见对应判定调用
     FAIL: check-route-permission
     ```

   - 这不是环境缺依赖或数据库问题，而是两边已意图的直接冲突：主线 PR #114 明确 `/health/live` 为 host 独占、public、不鉴权、不查库的存活探针；PR #113 的门禁明确要求 `x-permission: public` 的 handler 必须自带门禁证据（回环/令牌/显式拒绝）。未擅自选择放宽门禁、改健康探针为登录态、或加回环/ token 限制，因为这些都会改变其中一边的既定行为或安全语义。

未运行：

- `vendor/bin/phpunit --testsuite integration`、`tools/pre-merge.sh --full`：需要数据库 / `SAND_TEST_DB_URL` / `PRE_MERGE_DB`；本任务明确禁止启本机隔离测试库、禁止建库，故未跑。
- 未把主线慢档或 CI 慢档写成已经全部绿；本结果不包含慢档通过结论。

## 推送与 PR 复核

推送前再次 fetch，确认远端 `feat/route-permission-gate` 仍是开工预期的 `7e70541d600de2f704b3f838b49146a39805ae4c`，随后执行普通：

```text
git push origin feat/route-permission-gate
7e70541..b6fe43e  feat/route-permission-gate -> feat/route-permission-gate
```

推送后复核：

- `origin/feat/route-permission-gate`：`b6fe43e90d67dca5b68525df55f5c5026a992118`
- PR #113：`https://github.com/supdger/sandadmin/pull/113`
- `state=OPEN`
- `headRefOid=b6fe43e90d67dca5b68525df55f5c5026a992118`
- `baseRefName=main`
- `baseRefOid=1cd67b2a478c426346f1ac4bc55e5c5b32435717`
- `mergeable=MERGEABLE`（GitHub 文本可合并状态；不代表门禁或慢档已绿）
- `mergedAt=null`
- `closedAt=null`

推送后即时 `gh pr checks 113` 捕获到检查仍处于进行中/部分完成状态：dependency-audit、phpstan、快档 pre-merge 等有 pending；同一轮也已有 phpunit、security-regression 的 pass 记录。未把这些 pending 项写成通过。快照：`/Users/supdger/agent-work/assistant/rebase-pr113-main-1128/logs/pr113-checks-postpush.txt`。

## 明确未做事项

- 未合入 PR #113 或任何其他 PR；未 close PR；未新开重复 PR。
- 未发布、未出生产包、未部署。
- 未启本机隔离测试库，未建库，未为集成/慢档测试启动数据库。
- 未做 12k，未做第 128 号后续。
- 未修改 `feat/graceful-drain`、`feat/graceful-drain-1128`、`feat/outbound-http`，未进入或修改并行任务工作树 `~/agent-work/assistant/12k-graceful-drain-1128`、`~/agent-work/assistant/rebase-pr117-main-1128`。
- 未改 mysql-8.4 或 e2e 已登记允许失败口径。
- 未 rebase、未 force push、未 `reset --hard`、未 `--no-verify`。

## 需要主控决策的疑点

`/health/live` 的 public 无鉴权存活探针语义，与 PR #113 的「public 必须自带门禁证据」规则冲突。可选方向（仅列决策点，未实施）包括但不限于：把 host 独占健康探针作为门禁规则的明确基础设施例外、改变健康探针访问控制、或调整契约/门禁口径。三者都涉及安全语义或既定设计取舍，超出“只解冲突、不新增功能”的授权，故未擅自处理。

## 独立验收补记（2026-11-28）

- 独立验收结论：本轮「接线并更新原 PR」切片 PASS WITH ISSUES。git 拓扑、普通非重写推送形态、PR OPEN 未合并、冲突合并范围、RESULT 完备性均核验通过。
- merge commit `b6fe43e90d67dca5b68525df55f5c5026a992118` 的 parents 核验为 `7e70541d600de2f704b3f838b49146a39805ae4c` 与 `1cd67b2a478c426346f1ac4bc55e5c5b32435717`。
- 独立验收后复查 GitHub 当前 fast check：除本地已记录的 `FAIL: check-route-permission` 外，还出现一个 vitest unhandled error：`TypeError: Cannot read properties of null (reading 'nodeType')`，源自 `src/components/common/IconPicker.test.tsx` 运行期间 Semi UI Tooltip 异步/unhandled error。CI 中测试计数仍显示 `Test Files 125 passed (125)`、`Tests 536 passed | 2 skipped (538)`，但伴随 `Errors 1 error`，因此 fast check 失败。
- 与本次冲突解决的关系：`git diff --name-status 1cd67b2...b6fe43e` 不含 `web/` 文件，本地 fast 两次运行均未复现该 vitest 错误。暂无证据表明该错误由本次冲突解决引入，但它是 PR 当前额外的红色信号，合并前需另行复跑/排查。
- 本补记不代表该问题已解决，也不代表慢档已全部绿；前文本地检查结论不变，推送后即时 pending 快照以 `logs/pr113-checks-postpush.txt` 为准，本小节为其后续事实补充。
