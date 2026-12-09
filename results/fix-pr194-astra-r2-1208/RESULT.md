- 已一次修完 Astra 6.2 终审剩余 4 项缺陷：worker 回收顺序/失败重试、高危路由指标脱敏、任务上下文 `trace_id` 续传、演练清理与 Redis 断连断言、慢档 Redis service。
- 本地指定门禁与相关测试全部通过：`tools/pre-merge.sh --fast`、`check-test-integrity.php`、`naming_check.py code`、定向单测与 `RedisReconnectTest`（1 test / 10 assertions）。
- 已普通推送（无 force push）到 PR #194 分支 `feat/perf-observability-resilience-1208`，提交 `56b9ffa0c646462a6da081a27e238f68dcd586b8`；推送后 PR checks 全部通过，工作区干净。

## 修复摘要

1. `ProcessRecycle` 改为先发送 `SIGUSR2`，仅在信号发送成功后置位回收标志；信号失败或异常会记录 `worker_recycle_signal_failed` 且不置死标志，后续请求可重试。账本写入失败只记录 `worker_recycle_history_failed`，不再阻断信号发送。`WorkerRecycleHistory` 对打开、锁定、编码、截断、写入与 flush 失败改为显式抛出 `RuntimeException`，避免静默吞错。
2. `HttpMetrics` 将认证、MFA/TOTP、sudo、密码、会话、MCP、角色/权限、token/key/secret/credential/issue/sign 等高危后台路由统一折叠为 Prometheus 标签 `sensitive_admin`，避免按单个高危路由暴露调用次数；对应单测验证多类敏感路由聚合到同一序列且不泄露具体路径。
3. `RequestTraceResolver` 在无 inbound webman request 时读取 `RequestScope` 已绑定的 `trace_id` / `request_id`，后台任务外呼沿用当前任务链路，不再生成断裂的新 trace；接口注释同步明确该契约，并补了任务作用域续传单测。
4. `tools/accept-graceful-drain.php` 只在本次实际启动新 webman 进程后才允许清理阶段读取共享 PID 文件；若因同工作区已有服务拒绝启动，则不会误停已有服务。
5. `RedisReconnectTest` 断言 `CLIENT KILL` 至少真实断开 1 条连接，并验证恢复后实际 Redis 客户端可 `ping`、`set`、`get`、覆盖写和删除。
6. `.github/workflows/merge-gates-slow.yml` 的慢档 PHPUnit matrix job 已补 `redis:7.4` service、健康检查以及 `REDIS_HOST=127.0.0.1` / `REDIS_PORT=6379`，并确保 PHP 环境启用 redis 扩展。

## 验证证据

- `bash tools/pre-merge.sh --fast`：通过，最终输出“全部门禁通过”；其中 PHPUnit unit 全套为 `OK (1384 tests, 9640 assertions)`。
- `php tools/check-test-integrity.php`：通过，`集成违规=35 基线=35`，`PASS 测试完整性与静态豁免只减不增`。
- `python3 tools/naming_check.py code --diff`：通过。
- 定向单测：进程回收、指标脱敏、trace 续传相关测试通过（进程回收定向文件为 7 tests / 12 assertions）。
- Redis 集成测试：通过，`OK (1 test, 10 assertions)`。
- 推送后 `gh pr checks 194 -R supdger/sandadmin --watch` 全部通过，包括 `pre-merge --fast`、`test-integrity`、PHPStan、PHPUnit、dependency-audit、security-regression、PostgreSQL 15/17 与 MySQL 8.4 integration、Devin Review。

## 纪律核对

- 未触碰 `pet_retail`、进销存、旧 `sand-package` 或封存 `0001-0007` SQL。
- Integration 测试未使用 Fake/Stub/createStub/createMock/markTestIncomplete/markTestSkipped。
- 未新增 PHPStan 豁免；完整性基线未增加。
- 未新建 PR、未合并 PR；仅普通推送到既有 PR 分支。
- 慢档 workflow 本身仅在 `main` 推送、定时或手动触发时运行，本次验证为静态工作流修复加 PR 集成环境真实 Redis 测试通过。

=== RUN COMPLETE ===
