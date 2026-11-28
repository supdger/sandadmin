# PR113 再接含 PR118 当前主线 RESULT

时间：2026-11-28  
任务目录：`/Users/supdger/agent-work/assistant/rebase-pr113-after-118-1128/`  
模型要求：`model.txt` 内容为 `swe-2-1-high`。  
执行性质：只更新第 113 号单现有分支；不是合并者。

## 结论

已完成：在 fresh clone（本任务目录 `repo/`，未复用 `rebase-pr113-main-1128` 或 `pr113-live-evidence-1128`）中，把当前 `origin/main` 普通 merge 进 PR113 分支 `feat/route-permission-gate`，并已普通 push。

- PR113：<https://github.com/supdger/sandadmin/pull/113>
- PR 状态：**OPEN，未合并，未关闭**
- 更新后分支头：`e7ec20ec2ee4123a3422cdb20096d3e1711e83bb`
- push：`00ab02f..e7ec20e  feat/route-permission-gate -> feat/route-permission-gate`，普通 push，无 force
- `80cc850aa3acb06a267cd460dbce8cc7f9bbe883` 已是更新后分支头祖先：**是**
- 当前 `origin/main` 已是更新后分支头祖先：**是**
- 未发布、未出生产包、未部署、未启本机隔离测试库、未建库

## 开工时主线与分支状态

开工 fetch 后核验：

- 开工时 `origin/main` = `80cc850aa3acb06a267cd460dbce8cc7f9bbe883`
- 该提交即第 118 号单 merge commit：`Merge pull request #118 from supdger/feat/observability-base`
- 其 parents：
  - `ec6bb8798b153ebe09b07641d08dc2551b31db16`
  - `d7b38448ae58c8983cef3d9ee55178c613e5087c`
- 开工时 PR113 远端分支头 = `00ab02f1fe6a3f83219338b67f88b349688bce84`
- 开工时分支相对当前 main：`ahead 9 behind 5`，`80cc850` 尚不是祖先
- 开工前 `gh pr view 113`：`state=OPEN`、`headRefName=feat/route-permission-gate`、`headRefOid=00ab02f1fe6a3f83219338b67f88b349688bce84`、`mergedAt=null`、`closedAt=null`
- 未发现别人已先把 PR113 接到含 `80cc850` 的主线；未新开重复单
- 推送前再次 fetch，`origin/main` 仍为 `80cc850aa3acb06a267cd460dbce8cc7f9bbe883`，没有继续前进

## merge 与冲突情况

执行命令为普通：

```bash
git merge origin/main
```

未 rebase、未 force push、未 `reset --hard`、未使用 `--no-verify`。

结果：**没有发生冲突**，Git 以 `ort` 策略自动合并并生成 merge commit：

- merge commit：`e7ec20ec2ee4123a3422cdb20096d3e1711e83bb`
- parents：
  - `00ab02f1fe6a3f83219338b67f88b349688bce84`（PR113 原 head）
  - `80cc850aa3acb06a267cd460dbce8cc7f9bbe883`（当前 main）

无冲突原因：上一轮已把含第 117 号的主线接入 PR113 并解决过 `tools/pre-merge.sh` 门禁顺序冲突；本轮从 `ec6bb879` 到 `80cc850` 的增量主要是第 118 号 observability 内容，未与 PR113 的门禁文件再次产生文本冲突。因此本轮没有手工改写冲突块，也没有借机改设计或加新功能。

合并后核验关键门禁结构仍在：

- `tools/pre-merge.sh` 顺序为：契约一致性（第 3 步）→ 路由权限门禁（第 4 步）→ 危险函数白名单扫描（第 5 步）→ 输入输出三条禁令扫描（第 6 步）→ 出站 HTTP 原语扫描（第 7 步）→ dev-only 引用门禁（第 8 步）。
- 出站 HTTP 原语扫描仍在门禁序列中，未被路由权限门禁挤掉。
- `tools/dev-only-paths.txt` 同时保留：
  - `rm tools/check-route-permission.php`
  - `rm tools/check-no-dev-login.php`

存活探针证据保持上一轮落地形态，未重做设计、未放宽规则：

- `server/src/Http/LivenessProbe.php` 仍是唯一应答入口，`LivenessProbe::respond(string $message)` 不接收 Request、不查库、只回固定形态 200 + JSON `{status,message}`。
- `HealthController::live` 仍走 `return LivenessProbe::respond($message);`。
- `tools/check-route-permission.php` 仍用 token 级 `hasLivenessProbeCall()` 只认真实静态调用形态；注释、字符串、裸词、实例调用不算。
- 未给 `/health/live` 加路径白名单，未给探针加登录，未改成只允许本机访问，未把 `/health/ready` 与 live 混成一条豁免；本轮也未改 `/health/ready`。

## 本地检查结果

以下均在**未启动本机隔离测试库、未建库**前提下执行。依赖安装使用 `cd server && composer install --no-interaction` 与 `cd web && pnpm install --frozen-lockfile`；未执行生产构建。

### 1. PHPUnit unit

命令：

```bash
cd server && vendor/bin/phpunit --testsuite unit
```

结果：

- 退出码：0
- 关键输出：`OK (911 tests, 7461 assertions)`
- 日志：`logs/phpunit-unit.log`

说明：911 是本轮接入含第 118 号主线后的当前基数；未沿用旧 815 或上一轮 883 作为对新主线的数字。

### 2. PHPStan

命令：

```bash
cd server && vendor/bin/phpstan analyse --memory-limit=1G --no-progress
```

结果：

- 退出码：0
- 关键输出：`[OK] No errors`
- 日志：`logs/phpstan.log`

### 3. pre-merge fast

命令：

```bash
tools/pre-merge.sh --fast
```

结果：

- 退出码：0
- 关键输出：`全部门禁通过`
- 日志：`logs/pre-merge-fast.log`

快档内关键点：

- 契约一致性：PASS
- 路由权限门禁：通过，契约 operation 102 条、生成路由 102 条，全部路由已声明 x-permission 且 handler 存在对应判定，无 dev 路由泄漏
- 危险函数白名单扫描：PASS
- 输入输出三条禁令扫描：PASS
- 出站 HTTP 原语扫描：PASS，仍是独立第 7 步
- dev-only 引用门禁：PASS
- TypePHP diff 扫描：FAIL=0 / WARN=0
- strict types：通过，违规 23 条全部命中基线
- PHPStan level max：No errors
- deptrac：Violations 0 / Errors 0
- 命名自查与基线只减不增：通过
- 前端 `tsc --noEmit`、eslint、vitest：通过
- vitest：`Test Files 125 passed (125)`，`Tests 536 passed | 2 skipped (538)`
- 快档内 PHPUnit unit：`OK (911 tests, 7461 assertions)`

IconPicker 偶发 `TypeError`/`nodeType` 本轮未出现；未改前端、未另开修复单。

未跑 mysql-8.4 集成、PG/MySQL 全矩阵、覆盖率慢档或 e2e 慢档；`tools/pre-merge.sh --fast` 本身不包含这些慢档。本结果不声称主线慢档已经全部绿，也不把远端 GitHub checks 写成已逐项核验全绿。

## 推送后与 PR 核验

推送后再次 fetch 并核验：

```text
refs/heads/feat/route-permission-gate = e7ec20ec2ee4123a3422cdb20096d3e1711e83bb
refs/heads/main                      = 80cc850aa3acb06a267cd460dbce8cc7f9bbe883
```

本地祖先判定：

- `git merge-base --is-ancestor 80cc850aa3acb06a267cd460dbce8cc7f9bbe883 origin/feat/route-permission-gate`：真
- `git merge-base --is-ancestor origin/main origin/feat/route-permission-gate`：真
- `git rev-list --left-right --count origin/main...origin/feat/route-permission-gate`：`0 10`（即不再 behind main）

推送后 `gh pr view 113 --repo supdger/sandadmin` 返回：

- `url=https://github.com/supdger/sandadmin/pull/113`
- `state=OPEN`
- `headRefName=feat/route-permission-gate`
- `headRefOid=e7ec20ec2ee4123a3422cdb20096d3e1711e83bb`
- `mergeable=MERGEABLE`
- `mergedAt=null`
- `closedAt=null`

## 未做事项

- 未合并 PR113，未关闭 PR113
- 未合并任何其他单
- 未新开重复 PR
- 未发布、未出生产包、未部署
- 未启本机隔离测试库、未建库
- 未 rebase、未 force push、未 `reset --hard`、未 `--no-verify`
- 未做 12k、第 128 号后续、第 121 号或其他新项
- 未改并行作业 `12k-graceful-drain-1128` 或 `rebase-pr116-after-118-1128` 的分支/工作树
- 未改 mysql-8.4 或 e2e 已登记允许失败口径
- 未把主线慢档写成已经全部绿

## 证据文件

- `logs/phpunit-unit.log`
- `logs/phpstan.log`
- `logs/pnpm-install.log`
- `logs/pre-merge-fast.log`
- `logs/git-push.log`
