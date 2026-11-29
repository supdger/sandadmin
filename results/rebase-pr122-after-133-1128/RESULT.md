# RESULT — PR #122 接入含 #133 的当前主线

## 基本事实

- 任务模型：`swe-2-1-high`（已写入同目录 `model.txt`）。
- PR：<https://github.com/supdger/sandadmin/pull/122>
- PR 标题：`fix(log): 安全日志留存下限改为 6 个自然月折 184 天`
- PR state：`OPEN`；`mergedAt: null`；`closedAt: null`。
- 分支：`fix/log-retention`
- 开工前远端分支头：`6e39287efe696bb117a604ef9d364d3fa64ef2d3`
- 开工时 `origin/main`：`53f9044a51e370b37d250c2805e942ecdb497531`（第 133 号单合并提交）
- 收口复核时 `origin/main` 仍是：`53f9044a51e370b37d250c2805e942ecdb497531`
- 推送后远端分支头：`6fa708748a0c19089333237fda364d3c62ec6921`
- 本次合并提交：`6fa708748a0c19089333237fda364d3c62ec6921`，父提交为：
  - `6e39287efe696bb117a604ef9d364d3fa64ef2d3`（原 PR 头）
  - `53f9044a51e370b37d250c2805e942ecdb497531`（当前主线尖）

工作树是在本任务目录全新 clone 的：`/Users/supdger/agent-work/assistant/rebase-pr122-after-133-1128/repo`。未复用 `11c-log-retention-1128` 或其他旧工作树。

## 祖先与 behind 核验

推送后对远端引用执行核验：

```text
origin/main=53f9044a51e370b37d250c2805e942ecdb497531
origin/fix/log-retention=6fa708748a0c19089333237fda364d3c62ec6921
git rev-list --left-right --count origin/main...origin/fix/log-retention
=> 0	2
git merge-base --is-ancestor 53f9044a51e370b37d250c2805e942ecdb497531 origin/fix/log-retention
=> exit 0
```

含义：`53f9044a51e370b37d250c2805e942ecdb497531` 已是 `origin/fix/log-retention` 的祖先；相对当前 `origin/main` behind 为 0，ahead 为 2（原 PR 提交 + 本次 merge commit）。

## 冲突与解法

执行的是普通 `git merge origin/main`；未 rebase、未强推、未 `reset --hard`、未 `--no-verify`。

发生冲突：是，只有 `server/config/log.php`。

解法：只做冲突解开，两边意图都保留：

- 保留 PR #122 的安全日志留存下限：`security` 通道 `retention.days = 184`，`maxFiles = 185`（天数 + 1），没有退回 183 天或更短留存。
- 保留主线新增的安全通道 `processors`：`Sandadmin\Infra\Log\RequestScope`。
- 主线新增的单行 JSON formatter 已在自动合并部分保留；PR 的留存天数/滚动份数口径保留。

合并后本单仍有独有改动，不是空推。相对 `origin/main...HEAD` 的 diff 为 6 个文件、110 行新增、33 行删除：

```text
server/app/bootstrap/LogRetentionGuard.php
server/config/bootstrap.php
server/config/log.php
server/src/Infra/Log/LogRetentionPolicy.php
server/tests/Unit/App/LogRetentionGuardTest.php
server/tests/Unit/Infra/Log/LogRetentionPolicyTest.php
```

## 本地检查结果

未启动本机隔离测试库，未建库；以下检查均不需要数据库。

1. `cd server && composer install`
   - 结果：成功；`sand:publish` 完成。
   - 备注：Composer 发布过程按骨架临时改写过 `server/webman`、`server/windows.php`；已恢复为仓库内容，最终工作树无这类额外改动。

2. `cd server && vendor/bin/phpunit --testsuite unit`
   - 结果：通过。
   - 证据：`OK (956 tests, 7749 assertions)`。

3. `cd server && vendor/bin/phpstan analyse --memory-limit=1G`
   - 结果：通过。
   - 证据：`[OK] No errors`。

4. `tools/pre-merge.sh --fast`
   - 结果：退出码 0，`全部门禁通过`。
   - 覆盖内容包括：PHP 语法、模块测试目录、契约一致性、路由权限门禁、危险函数扫描、输入输出禁令扫描、出站 HTTP 原语扫描、dev-only 引用门禁、TypePHP diff 扫描、strict types、PHPStan、deptrac、命名 diff 自查、基线只减不增、前端 `pnpm install --frozen-lockfile` / `tsc --noEmit` / `eslint` / `vitest run`、PHPUnit unit 套件。
   - 前端 vitest 证据：`Test Files 125 passed (125)`，`Tests 536 passed | 2 skipped (538)`。
   - 快档内 PHPUnit unit 证据：`OK (956 tests, 7749 assertions)`。
   - 命名自查出现 `WARN 注释占比 *.php 25.9%`，但门禁未判 FAIL，`tools/pre-merge.sh --fast` 最终结果仍为全部通过。

## GitHub 状态补充

推送后 `gh pr view 122` 复核：PR 仍 `OPEN`，head 已更新为 `6fa708748a0c19089333237fda364d3c62ec6921`。当时 `mergeStateStatus` 为 `UNSTABLE`。

收口时 `gh pr checks 122` 快照里已有若干检查通过（phpunit、phpstan、security-regression、dependency-audit），同时仍有 pending 项（快档）。这里只记录该快照，不把 GitHub 检查写成全部通过，也不把主线慢档写成已经全部绿。

## 边界确认

- 只推送了现有分支 `fix/log-retention`，普通 push：`6e39287..6fa7087`。
- 未新开重复 PR。
- 未合并 PR、未关闭 PR。
- 未发布、未出生产包、未部署。
- 未启动本机隔离测试库、未建库。
- 未做第 128/121/124/123/120/95/96/79/127 号单或其他额外开发项。
