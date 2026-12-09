在仓库 supdger/sandadmin 上，目标分支为 PR #194 的分支（`gh pr view 194 -R supdger/sandadmin --json headRefName -q '.headRefName'`，当前 HEAD `b2be52fe`）。

Astra 6.2 终审已确认范围（79 文件无禁区触碰）与 17/17 CI 通过，仅剩以下 4 处精准缺陷，请一次全部修完，不要破坏已有通过项：

1. **修复内存回收顺序与失败重试**（`server/src/Infra/Runtime/ProcessRecycle.php:133-148`、`WorkerRecycleHistory.php:44-52`）：
   - 先发送 `SIGUSR2`（并在信号发送成功后再置位“已请求回收”），账本写入失败只记日志不阻断信号发送；信号发送失败或异常时不置死标志位，允许后续请求重试回收。补对应单测覆盖“账本写入失败仍发信号”和“信号失败允许重试”。
2. **补齐高危路由指标脱敏与任务外呼 `trace_id` 透传**（`server/src/Infra/Observability/HttpMetrics.php:70-82`、`server/src/Infra/Http/RequestTraceResolver.php:36-45`）：
   - 角色授权、MFA/sudo、密钥签发等高危路由在 Prometheus 指标中归类为统一脱敏分组标签（如 `sensitive_admin`），不按单个高危路由暴露调用次数；
   - 后台任务上下文已绑定 `trace_id` 时，任务发起 HTTP 外呼（或解析当前追踪上下文）复用当前任务的 `trace_id`，不再重新生成断裂链路。补对应单测。
3. **修复平滑重载演练误杀已有服务与 Redis 演练断言**（`tools/accept-graceful-drain.php:808-813`、`server/tests/Integration/Infra/Resilience/RedisReconnectTest.php:21-39`）：
   - `accept-graceful-drain.php` 若发现同一工作区已有服务而拒绝启动时，记录“本次未启动新进程”标志，清理阶段严禁读取共享 PID 文件停掉已有服务（只清理自己本次实际拉起的 PID）；
   - `RedisReconnectTest.php` 断言真实断开了至少 1 条活跃连接（`>= 1`，不再接受 0），并验证应用实际缓存/Redis 客户端在断连恢复后能正常读写。
4. **修复合入 `main` 后慢档工作流缺少 Redis 服务**（`.github/workflows/merge-gates-slow.yml:48-76`）：
   - 在慢档运行完整 PHPUnit 的 job 中补齐 `redis` service 容器与 `REDIS_HOST` / `REDIS_PORT` 环境变量，确保 `RedisReconnectTest` 合入 `main` 后真实运行并通过（无跳测、无失败）。

### 纪律
- 只改上述相关代码、工作流与测试，严禁触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- 严禁在 Integration 测试中使用 Fake/Stub/createStub/createMock/markTestIncomplete/markTestSkipped，严禁新增 phpstan 豁免。
- 跑通 `bash tools/pre-merge.sh --fast`、`php tools/check-test-integrity.php`、`python3 tools/naming_check.py code` 及相关单测/集成测试。
- 普通 `git push` 到 PR #194 所在分支（严禁 force push），不新建 PR，不合并 PR。
- 结果写入 `RESULT.md`，首段写 3 行要点，末行输出 `=== RUN COMPLETE ===`。
