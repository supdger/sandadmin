# PR113 接含 PR117 主线并补进程存活探针证据 RESULT

时间：2026-11-28  
任务目录：`/Users/supdger/agent-work/assistant/pr113-live-evidence-1128/`  
模型要求：`model.txt` 内容为 `swe-2-1-high`。  
执行性质：只更新 PR113 分支，不是合并者。

## 结论

已完成：PR113 现有分支 `feat/route-permission-gate` 已普通 merge 开工时的 `origin/main`（`ec6bb8798b153ebe09b07641d08dc2551b31db16`，含第 117 号），并按技术总监裁定补上 `/health/live` 进程存活探针证据；分支已普通 push。

- PR113：<https://github.com/supdger/sandadmin/pull/113>
- PR 状态：**OPEN，未合并，未关闭**
- 更新后分支头：`00ab02f1fe6a3f83219338b67f88b349688bce84`
- push：`b6fe43e..00ab02f`，普通 push，无 force
- `ec6bb8798b153ebe09b07641d08dc2551b31db16` 是当前 HEAD 祖先：已验证为真
- GitHub PR 状态核验：`state=OPEN`、`headRefOid=00ab02f1fe6a3f83219338b67f88b349688bce84`、`mergeable=MERGEABLE`
- 未发布、未出生产包、未部署、未启隔离库、未建库

独立验收：`VERIFICATION_REPORT.md` 结论 **PASS**。验收人独立复跑了 route-permission、unit、phpstan、pre-merge --fast 与 PR/git 状态，并非只转述执行报告。

## 开工时主线与远端状态

执行子代理开工时先 fetch，核验：

- 开工时 `origin/main` = `ec6bb8798b153ebe09b07641d08dc2551b31db16`
- 该 SHA 即任务指定的第 117 号合入后的主线头
- 远端 `refs/heads/feat/route-permission-gate` 初始 head = `b6fe43e90d67dca5b68525df55f5c5026a992118`
- PR113 初始为 OPEN，`mergeable=CONFLICTING`
- 未发现别人已抢先接到 `ec6bb87` 并补同等证据，因此未新开重复单，直接更新现有分支

补充记录：独立验收时发现主线后来又前进到 `80cc850aa3acb06a267cd460dbce8cc7f9bbe883`（`ec6bb87` 仍是其祖先）。本任务按要求在开工时接的是当时的 `origin/main`=`ec6bb87`；后续主线继续演进不属于本轮额外接线范围，此处仅如实记录。

## merge 冲突与解决

执行的是普通：

```bash
git merge origin/main
```

未 rebase、未 force push、未 reset --hard、未使用 `--no-verify`。

唯一冲突文件：`tools/pre-merge.sh`。

冲突原因：

- PR113 分支把「路由权限门禁」插入原门禁序列并重编号；
- 主线第 117 号把「出站 HTTP 原语扫描」插入相近位置并重编号；
- 两边对同一区块步骤编号冲突。

解决方式：

- 两边门禁意图都保留；
- 路由权限门禁位于契约一致性之后、危险函数扫描之前；
- 出站 HTTP 原语扫描保留为后续第 7 步，未被挤掉；
- 后续步骤注释编号顺移，使注释编号与真实执行顺序一致；
- `tools/dev-only-paths.txt` 自动合并无冲突，并同时保留：
  - `rm tools/check-route-permission.php`
  - `rm tools/check-no-dev-login.php`

merge commit：`714183f`；其双亲为原分支头 `b6fe43e` 与主线头 `ec6bb87`。

## 存活探针证据落地

按裁定实现，没有放宽 public 规则，没有路径白名单，没有给探针加登录，没有限制只允许本机，也没有让门禁认裸词或注释。

### 专门方法

新增：

- 类：`Sandadmin\Http\LivenessProbe`
- 文件：`server/src/Http/LivenessProbe.php`
- 方法：`LivenessProbe::respond(string $message): Response`

约束：

- 方法签名不接收 Request，因此结构上不读请求体/查询参数，更不能按输入分支；
- 不查库、不查 Redis、不读请求态；
- 只返回固定形态：`200 + JSON {status:'ok', message:<探针文案>}`；
- 空文案固定回落为 `'live'`；
- 类注释约束 `$message` 只能是语言包固定探针文案，不得喂请求派生内容。

### HealthController::live

`Sandadmin\Http\HealthController::live` 已改为走：

```php
return LivenessProbe::respond($message);
```

行为保持简单存活应答，不查库、不鉴权、不回敏感信息。

### ready 是否改动

未改 `/health/ready`。当前契约与路由中只有 `/health/live`；`/health/ready` 尚不存在，未被顺便接入或改语义，也没有与 live 混成一条豁免。

### 门禁如何只认调用形态

`tools/check-route-permission.php` 新增 `hasLivenessProbeCall()`：

- 用 `token_get_all` 做 token 级识别；
- 只认真实静态调用形态 `LivenessProbe::respond(`，包括同命名空间短名与全限定名；
- 注释、字符串字面量、`LivenessProbe::class` 裸词、实例调用 `$probe->respond(`、别的方法名、缺括号形态都不算；
- 门禁脚本中没有 `/health/live` 路径判断，不是路径白名单；
- 既有 `PUBLIC_GUARD_EVIDENCE` 未改动；存活探针调用只在 `x-permission=public` 且既有证据都不命中时兜底计入；
- 未放宽其他 public 证据规则。

独立验收还做了探针实测：真实调用/FQCN 返回 true；注释、字符串、实例调用、`::class` 裸词、别的方法、缺括号均返回 false。

### 测试

新增/调整：

- `server/tests/Unit/Http/LivenessProbeTest.php`
  - 固定 200/JSON/{status,message}
  - 空文案回落 `live`
- `server/tests/Unit/Tools/RoutePermissionGateTest.php`
  - 正例：短名、全限定、跨行真实静态调用
  - 反例：行注释、块注释、doc 注释、字符串字面量、`::class` 裸词、实例调用、其他方法名、缺括号、空串
  - 真实接线回归：`HealthController.php` 源码必须含可识别调用形态
- `server/phpstan.neon.dist` 按仓内既有模式登记 `scanFiles`，使单测 require 工具脚本时符号可见

`check-route-permission` 修复前已复现原失败；修复后独立复跑通过：102/102 路由均有 x-permission 且 handler 存在对应判定，无 dev 路由泄漏。

## 本地验证命令、退出码、关键输出

以下均在**未启动本机隔离测试库、未建库**前提下执行。

### 1. PHPUnit unit

命令：

```bash
cd server && vendor/bin/phpunit --testsuite unit
```

结果：

- 退出码：0
- 关键输出：`OK (883 tests, 7389 assertions)`

说明：883 是接入含第 117 号主线后的当前基数；未再拿旧基数 815 或中间口径 872 对比。

### 2. PHPStan

命令：

```bash
cd server && vendor/bin/phpstan analyse --no-progress
```

结果：

- 退出码：0
- 关键输出：`[OK] No errors`

### 3. pre-merge fast

命令：

```bash
tools/pre-merge.sh --fast
```

结果：

- 退出码：0
- 关键输出：全部门禁通过
- 路由权限门禁：通过
- 出站 HTTP 原语扫描：通过，且仍在门禁序列中，未被挤掉
- 前端 vitest：`Test Files 125 passed (125)`，`Tests 536 passed + 2 skipped`
- IconPicker：本轮两轮 fast 中 `IconPicker.test.tsx` 均正常通过，unhandled TypeError(nodeType) 未出现

原快档失败有两项，此处明确分开记录：

1. `check-route-permission` 对 `/health/live` 缺证据的实打实门禁失败：本轮已按裁定补证据并转绿；
2. IconPicker unhandled TypeError(nodeType) 偶发失败：本轮未改前端、未另开修复单；本地重跑未出现该 flake。

未跑 mysql-8.4 集成与 e2e 慢档；`pre-merge.sh --fast` 本就不含这些慢档。不把主线慢档写成已经全部绿，也不把远端 GitHub checks 写成已逐项核验全绿。

## 命名与规范自查

按队列脚本 `/Users/supdger/agent-work/grokbot/devin-queue/naming_check.py` 对 diff 做了自查：

- `naming_check.py code ...`：退出码 0，无 FAIL/WARN
- `naming_check.py notes ...`：退出码 0，仅 INFO 注释占比 8.8%
- `naming_check.py terms ...`：退出码 0，无 FAIL/WARN
- 无新增/改动 SQL 迁移，sql 检查无对象

过程中曾出现一条类注释长度 WARN，交付前已修正；最终轮无 WARN。

## 变更范围

本轮 diff 仅在 server/tools 范围内，未改前端。主要包括：

- `tools/pre-merge.sh`
- `tools/check-route-permission.php`
- `tools/dev-only-paths.txt`（自动合并后保留两边剔除项）
- `server/src/Http/LivenessProbe.php`
- `server/src/Http/HealthController.php`
- `server/tests/Unit/Http/LivenessProbeTest.php`
- `server/tests/Unit/Tools/RoutePermissionGateTest.php`
- `server/phpstan.neon.dist`

未做事项：

- 未合并/关闭 PR113
- 未新开重复 PR
- 未发布、未出生产包、未部署
- 未启本机隔离测试库、未建库
- 未 rebase、未 force push、未 reset --hard、未 `--no-verify`
- 未改前端、未处理 IconPicker、未另开修复单
- 未做 12k、第 128 号后续、第 121 号或其他新项
- 未触碰并行作业分支/工作树：`feat/graceful-drain`、`feat/graceful-drain-1128`、`feat/observability-base`、`feat/package-reject-migrations`

## 证据文件

- 执行报告：`/Users/supdger/agent-work/assistant/pr113-live-evidence-1128/EXECUTION_REPORT.md`
- 独立验收报告：`/Users/supdger/agent-work/assistant/pr113-live-evidence-1128/VERIFICATION_REPORT.md`
