# RESULT — PR #270 三处 P1 定点修复

## 提交与推送

- 仓库：`supdger/sandadmin`
- 分支：`feat/1x-perf-and-chaos-suite-1221`
- 提交：`0459c6c17bf6c9f6f48ded288538040782b3014c`
- 提交标题：`fix: 封闭演练隔离身份与恢复证据缺口`
- DCO：已包含 `Signed-off-by: supdger <supdger@163.com>`
- 推送：已 fast-forward 推送到原分支 `828fc70..0459c6c`；未 force-push，未新建 PR，未改 `/Users/code`
- 临时克隆：`/Users/supdger/agent-work/assistant/81-swe-fix-270-3-p1s-1223/sandadmin-pr270` 已删除

## 修改范围

共 14 个定点文件：

- `tools/perf/lib/HttpClient.php`
- `tools/perf/lib/IsolationGuard.php`
- `tools/perf/lib/WorkerProcess.php`
- `tools/perf/lib/LoadRunner.php`
- `tools/perf/lib/WhitelistCommand.php`
- `tools/perf/lib/ReportGenerator.php`
- `tools/perf/bench-orchestrator.php`
- `tools/perf/chaos-orchestrator.php`
- `tests/Perf/HttpClientTest.php`（新增）
- `tests/Perf/WhitelistCommandTest.php`（新增）
- `tests/Perf/IsolationSafetyTest.php`
- `tests/Perf/LoadRunnerTest.php`
- `tests/Perf/ReportGeneratorTest.php`
- `tests/Perf/WorkerProcessTest.php`

未改 `tools/perf/run-chaos.sh`、`tools/perf/run-benchmark.sh`、`tools/perf/lib/DbProbe.php` 或其他无关文件。

## 定点修复内容

1. 隔离、容器 ID 与直连：
   - `HttpClient` 显式设置 `CURLOPT_PROXY => ''`、`CURLOPT_NOPROXY => '*'`，避免继承代理环境变量。
   - 实际使用的数据库管理连接先做 loopback、server/.env、容器/端口归属核验，核验完成后才 `ping()` 或用于登录/断连。
   - Docker inspect 必须存在唯一 `Id`；数据库 restart、Redis stop/start 及恢复 shutdown 全部使用核验后的容器 ID，不再按名称操作。
   - Webman master/worker 绑定启动身份指纹；macOS 无 `/proc` 时用 `lsof`/`ps` 降级核验，查不清则拒绝。

2. PID 复用与 reload 绑定：
   - 压测子进程以 `pid => fingerprint` 登记，fork 到登记窗口用 `pcntl_sigprocmask` 阻塞 SIGINT/SIGTERM，恢复后显式 dispatch。
   - 子进程收割后立即从回收集合移除；SIGTERM/SIGKILL 前重新核对进程启动身份。
   - reload 压测子进程同样绑定指纹；`runtime/webman.pid` 第一行必须等于开场核验的 master PID，且 master 指纹未变，否则拒绝 reload。
   - worker chaos 在 SIGKILL 前复核 victim worker 指纹。

3. 恢复证据与 Redis 原始样本：
   - 真实/干跑演练结果统一要求 `recovery_marker_retained` 为布尔值；缺失、类型错误或仍为 true 都门禁失败。
   - Redis 故障期记录逐次原始样本：live/ready HTTP 状态、curl 错误字符串、响应体 `status` 字段。
   - 报告生成器独立复算 `degraded_ready_observed`、`live_during_fault`、`controlled_5xx_only`；样本缺失、形状错误、未证明降级/存活/受控 5xx，或汇总值与复算冲突均失败。

## 本地实测

- 定点 PHPUnit：
  - 命令：`server/vendor/bin/phpunit tests/Perf/IsolationSafetyTest.php tests/Perf/LoadRunnerTest.php tests/Perf/ReportGeneratorTest.php tests/Perf/WorkerProcessTest.php tests/Perf/WhitelistCommandTest.php tests/Perf/HttpClientTest.php --colors=never`
  - 结果：`OK (64 tests, 265 assertions)`
- 本地全量 `server/vendor/bin/phpunit tests/Perf --colors=never`（macOS，Bash 3.2，无 `/proc`）：
  - 结果：`Tests: 83, Assertions: 368, Failures: 3`
  - 3 个失败都在本次未修改文件中，且为既有平台兼容问题：
    1. `tests/Perf/DbProbeTest.php:60`：依赖 Linux `/proc` 反查 TCP 客户端端口；
    2. `tools/perf/run-chaos.sh:68`：macOS Bash 3.2 对空数组 `${ARGS[@]}` + `set -u` 报错；
    3. `tools/perf/run-benchmark.sh:126`：macOS Bash 3.2 对命令替换赋值变量可见性报错。
  - 本次提交未改这 3 个实现/测试文件；同一全量套件已在上海 Linux CI 的 `phpunit` job 通过，见下文。
- PHPStan：
  - 命令：`cd server && vendor/bin/phpstan analyse -c plugin/sandadmin/phpstan.neon.dist --no-progress`
  - 结果：`[OK] No errors`
- 变更 PHP 语法：14 个变更/新增 PHP 文件逐个 `php -l` 通过。
- `git diff --cached --check`：PASS。
- 命名自查（提交暂存 diff 口径）：
  - 仓内 `tools/naming_check.py code`：exit 0，无 FAIL/WARN；
  - 仓内 `tools/naming_check.py notes`：exit 0，仅注释占比 INFO；
  - 全局 `~/agent-work/grokbot/devin-queue/naming_check.py code/notes`：exit 0，无 FAIL/WARN；
  - PR 全量 diff 的 `terms`：exit 0。
- 测试完整性：`php tools/check-test-integrity.php --base origin/main` → `PASS 测试完整性与静态豁免只减不增`。
- 基线只减不增：`tools/check-baseline-shrink.sh origin/main ...` → phpstan baseline `0 -> 0`、strict-types `23 -> 23`、naming-allow `6 -> 6`，PASS。
- 暂存内容审查：`scan_change_quality.py` `failures=0`；5 条 `BRANCH_ACCUMULATION` review lead 已逐条核对，均来自本次刻意增加的 fail-closed 核验分支，不是无关补丁链。提交前已记录并通过 `--repository-review check`，临时克隆内 pre-commit hook 校验通过。

## PR diff 口径命名 WARN 逐条说明

以下 WARN 只在 `origin/main...HEAD` 的整个 PR diff 口径出现；本次提交自己的 diff 无 WARN。它们均为本 PR 既有代码/测试命名或因行号移动被重新扫到，未由 `0459c6c` 新增：

1. `tests/Perf/IsolationSafetyTest.php:397 chaosWrapperCommand`：既有 wrapper 测试辅助函数名，本次未改名；WARN 误把 `Wrapper` 当空泛词，但这里指 shell wrapper，含义具体。
2. `tests/Perf/ScriptArgumentsTest.php:48 testWrapperRejectsUnknownArgumentAndBadDatabaseType`：未修改文件中的既有测试名，同上。
3. `tools/perf/chaos-orchestrator.php:607 $newPid`：既有“新拉起 worker PID”证据字段语义，属于成对 before/after 观察值。
4. `tools/perf/generate-report.php:51 $temp`：未修改文件中的既有临时目录变量。
5. `tools/perf/lib/IsolationGuard.php:180 $actual`：既有 token 文件实际值对照变量。
6. `tools/perf/lib/IsolationGuard.php:240 $cwdReal`：既有 `realpath` 结果变量，`Real` 是路径解析语义不是含糊修饰。
7. `tools/perf/lib/IsolationGuard.php:329 $actualValue`：既有期望值/实际值成对对照变量。
8. `tools/perf/lib/IsolationGuard.php:390 $actualName`：既有 inspect 实际容器名对照变量。
9. `tools/perf/lib/PerfMath.php:77 $actual`：未修改文件中的既有实测值统计变量。
10. `tools/perf/lib/ReportGenerator.php:529 $newPid`：既有 worker 恢复证据字段语义，同第 3 条。

## GitHub 门禁实测

push 事件：

- `merge-gates` run `51499085170`：`success`
  - `phpunit` pass（该 job 在 Linux 执行完整 `tests/Perf`）
  - `phpstan` pass
  - `test-integrity` pass
  - `security-regression` pass
  - `快档：pre-merge --fast` pass
  - `postgres-integration-pg15` pass
  - `postgres-integration-pg17` pass
  - `mysql-integration-mysql8.4` pass
- `dependency-audit` run `51499085284`：`success`

pull_request 事件：

- `merge-gates` run `51499096031`：`success`（同一批 job 全 pass）
- `dependency-audit` run `51499096164`：`success`

`gh pr checks 270` 中上述 GitHub Actions 全 pass；`Devin Review` 仍显示 pending（页面提示另有 4 个既有 findings 正在处理），这不是本次 3 个指定 P1 的交付范围，本次未扩题处理。

## 未做/限制

- 本机 colima/Docker socket 不存在，未进行真实 Docker 容器故障演练；容器 ID 行为由 fake-docker fixture、专项测试和 CI 套件验证。
- 未做生产部署、未做全站人工验收；本任务只覆盖 perf/chaos 工具的定点修复与门禁验证。
- macOS 本地 3 个既有平台兼容失败未扩范围修复；Linux merge gate 已全绿。
