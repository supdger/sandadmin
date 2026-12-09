平滑重载/优雅停机：实测 PASS，普通请求 `normal_failed=0`、`normal_5xx=0`，有限 SSE 18 个事件完整收完，慢 SSE hard cutoff 为 reload 后 29902 ms；首轮另暴露 metrics 预检抖动，见 D1。
Redis 断连恢复：实测 PASS，真实 Redis 7.2.7 上由服务端 `CLIENT KILL` 断开业务连接后，`ping/get/set/get` 全部恢复，PHPUnit `OK (1 test, 10 assertions)`。
压测基准：4 worker/c64 实测 `empty` QPS 27801.8、P95 775068 μs、P99 868973 μs；`plugin` QPS 10098.75、P95 44970 μs、P99 79197 μs；全场景精确非预期状态率均为 0。

# 1. 执行对象与边界

- 仓库：`supdger/sandadmin`，`main`，HEAD `fc085b52313171b4d633d0f0e27797ec7647c515`（PR #194）。
- 本任务目录内的克隆：`sandadmin/`；未推送、未改 `main`。验收结束后 `git status --short` 为空。
- 未触碰 `pet_retail`、进销存、旧 `sand-package` 源码或封存 `0001-0007` SQL；这里的 0001-0007 仅指本仓现行迁移文件被复制到验收库执行。
- Docker Desktop 未启动，也未使用容器；本机服务直接运行。
- 本机环境：macOS Darwin 27.2.0 arm64，PHP 8.4.18，Workerman 5.2.3，wrk 4.2.0，Redis 7.2.7，PostgreSQL 18.4，MySQL 8.4.13（127.0.0.1:33306 探活）。`ulimit -n` 已提升到 10240；无 event 扩展，Workerman 使用 Select 事件循环。

# 2. 数据服务与真实运行态

- Redis：127.0.0.1:6379，`PING=PONG`。
- PostgreSQL：127.0.0.1:5432，创建本任务专用库 `sandadmin_live_accept_1208`，执行 `0001` 至 `0007` 迁移全部成功；恢复点登记为 `local-live-bench-drill-1208-preup`。
- MySQL：127.0.0.1:33306 实测 `SELECT version()` 返回 8.4.13；真实 Webman 运行态选用 PostgreSQL，未再建 MySQL 验收库。
- 真实 Webman 运行态：1 个 web worker + 1 个 task worker，HTTP `19130`、channel `19131`，使用上述 PostgreSQL 库与本地 Redis 配置启动；结束后两端口均已释放。
- 验收库 `sandadmin_live_accept_1208` 仍保留用于复核；未执行 drop，避免未经授权的数据删除。

# 3. 平滑重载与优雅停机演练

命令：`ulimit -n 10240; php tools/accept-graceful-drain.php`

第二轮完整实测结果：

```text
PASS graceful_reload finite_streams=3 stream_events=18 normal_ok=2057 normal_retried=15 normal_failed=0 normal_5xx=0
PASS hard_cutoff eof_after_reload_ms=29902 normal_failed=0
PASS graceful_drain_acceptance http_port=19100 channel_port=19101
INFO ports_released=19100,19101
real 53.11
```

结论：两轮 release sequence 均观察到 503 摘流后恢复 200；3 路有限 SSE 完整收完；慢 SSE 在 28–35 秒硬切断窗口内被切断（29902 ms）；普通请求零失败、零 5xx；端口释放。证据：`evidence/graceful-drain-run2.out`、`evidence/graceful-drain-run2.err`、`evidence/graceful-drain-pass.log`。

# 4. Redis 断连恢复实测

命令：

```bash
cd server
SAND_TEST_REDIS_HOST=127.0.0.1 SAND_TEST_REDIS_PORT=6379 SAND_TEST_REDIS_DB=0 \
  vendor/bin/phpunit --filter RedisReconnectTest --testsuite integration --colors=never
```

结果：`OK (1 test, 10 assertions)`，耗时 0.014 s。测试路径是真实 ext-redis 客户端先写入并 ping，再用管理连接执行 `CLIENT KILL ID <业务连接>`，随后同一只 `RedisResilientClient` 重连并完成 `ping/get/set/get`。证据：`evidence/redis-reconnect.out`。

# 5. 性能压测基准

命令：

```bash
ulimit -n 10240
php tools/bench/run.php --duration=10 --repeat=3 --workers=4 --threads=4 --port=19120
```

输出目录：`sandadmin/server/runtime/bench/20261209T070423Z-fc085b5`；门禁 `PASS`。注意：PR #194 的该基准脚本按设计是**无库基线**，会把 DB/Redis 指向关闭端口并断言 web worker 无 DB/Redis TCP 连接；真实 PG/Redis 服务在旁运行，但该性能数字不代表真实业务库吞吐。

| 场景 | QPS 中位 | P50 μs | P95 μs（从原始 runs 汇总） | P99 μs | 传输错误/10万请求 | 精确非预期状态率 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| empty | 27801.8 | 941 | 775068 | 868973 | 363.04 | 0 |
| health | 27811.46 | 1015 | 708706 | 816524 | 390.97 | 0 |
| json | 27703.72 | 1762 | 413296 | 514908 | 491.89 | 0 |
| auth-pass | 27640.24 | 1822 | 369425 | 498150 | 511.39 | 0 |
| auth-reject | 16737.1 | 3347 | 12298 | 82920 | 338.88 | 0 |
| validate-valid | 26035.03 | 1995 | 462993 | 555616 | 468.14 | 0 |
| validate-invalid | 15663.55 | 3563 | 9264 | 75249 | 343.37 | 0 |
| write-state | 16768.95 | 3244 | 82949 | 216127 | 416.16 | 0 |
| cache-read | 26217.4 | 1968 | 444353 | 538857 | 487.71 | 0 |
| item | 26664.4 | 1783 | 359387 | 585143 | 579.84 | 0 |
| plugin | 10098.75 | 2413 | 44970 | 79197 | 0 | 0 |

补充观测：

- 传输错误列为 wrk socket/read/write/timeout 折算，不是服务端非预期 HTTP 状态；独立精确状态校验轮全部场景非预期状态为 0。
- 多个场景 P95/P99 长尾明显。夹具说明 web 进程按框架默认 `max_requests=10000` 平滑回收，本轮 QPS 很高，回收窗口频繁；本次未另开专项做因果归因，不能把长尾直接判为业务代码缺陷。
- web worker RSS：压测前 4 进程合计 104.9 MiB、单进程最大 27.8 MiB；主测量后合计 106.4 MiB、单进程最大 28.0 MiB，增加约 1.5 MiB（约 1.4%）。after PID 已因回收替换，不是同一 PID 的常驻增长曲线。
- SSE：独立 1 worker 实例挂 50/50 路慢上游流，慢上游窗口内普通 ping P50 1.0 ms、P95 1.1 ms、max 1.1 ms，`PASS`。

证据：`evidence/perf-result.json`、`evidence/perf-report.md`、`evidence/perf-env.json`、`evidence/perf-sse.txt`。

# 6. 高危路由指标脱敏与 trace 实测

## 6.1 HTTP trace

真实运行态请求 `/health/live` 时传入：

```text
traceparent: 00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-1111111111111111-01
x-request-id: acceptrq1208live
```

响应头实测：`X-Trace-Id: aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa`，`X-Request-Id: acceptrq1208live`，均精确匹配。证据：`evidence/live-headers.txt`、`evidence/live-header-check.json`。

## 6.2 高危路由指标脱敏

真实运行态调用 `GET /api/admin/v1/auth/password-policy` 返回 200 后抓取 `/health/metrics`（Bearer 令牌只存在于本轮进程环境，未写入报告）。实测出现：

```text
sandadmin_http_requests_total{method="GET",route="high-risk",status_class="2xx",worker_pid="90640"} 1
```

同时未在 metrics 中发现原始路径 `/api/admin/v1/auth/password-policy`，也未发现 `tenant_id/user_id/request_id/trace_id/password/token/session/cookie` 作为标签值输出。证据：`evidence/metrics.txt`、`evidence/metrics-check.txt`。

## 6.3 task_worker 的 trace_id 透传

由于当前 `main` 中没有任何生产 HTTP 业务接口调用 `TaskDispatcher`（检索到的调用点只有 `server/bin/task-dispatch.php` 与 `TaskRuntime` 装配），无法在不改 `main` 的前提下完成「真实 HTTP 请求 → 业务接口内部调用 TaskDispatcher → task_worker」的端到端验证。本次采取了不改源码的最强实测链：

1. 真实 HTTP 请求确认 `trace_id/request_id`；
2. 在 CLI 中通过同一个 `RequestScope` 绑定这组值，再调用真实 `TaskDispatcher::dispatch('noop')` 投递到真实 PostgreSQL；
3. 真实运行中的 task_worker 认领该任务；
4. 为观察日志注入，在验收库安装只在 `state=succeeded` 且该 trace 命中时raise 的临时触发器，强制一次失败；触发器随后已删除；
5. 再投递第二条无故障 noop，确认 task_worker 正常执行成功。

实测结果：

- 第一条任务 `75824128-489d-45e1-bb9c-d225d7040530` payload 中 `__context.request_id=acceptrq1208live`、`__context.trace_id=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa`；task_worker 真实执行期间产生的 JSON 日志同时含 `request_id`、`trace_id`、`task_id`、`attempt:1`。
- 第二条任务 `c6b304a2-71a6-4d99-a4cf-30c7550ec374` 在无故障注入下由真实 task_worker 执行到 `succeeded`。
- 证据：`evidence/task-dispatch.json`、`evidence/task-db-context.txt`、`evidence/task-trace-log.txt`、`evidence/task-dispatch-success.json`、`evidence/task-check.txt`。

结论：**TaskDispatcher payload 保留键与 TaskExecutor RequestScope 注入机制在真实 task_worker 中实测通过**；但「业务 HTTP 入口触发 TaskDispatcher」目前在 main 上不存在真实调用链，这一项只能算机制级验证，不能宣称业务端到端全覆盖。

# 7. 发现的问题与复现步骤

## D1：`accept-graceful-drain.php` 启动初 metrics 预检存在 worker 命中抖动（脚本缺陷/ flaky gate）

第一次执行同一命令失败：

```text
FAIL /health/metrics 未导出 HTTP 指标
real 0.81
```

复现步骤：

```bash
git clone --branch main https://github.com/supdger/sandadmin.git
cd sandadmin/server && composer install
cd .. && ulimit -n 10240 && php tools/accept-graceful-drain.php
```

相关位置：`tools/accept-graceful-drain.php:661` 首次 `/health/live` 成功即返回，`:669-672` 立即抓取 `/health/metrics`；脚本又要求 2 个 web worker（`:687`）。`/health/metrics` 只导出当前命中 worker 的进程内指标，且当前这次 metrics 请求本身要等响应结束后才计入。因此若第一次 live 与第一次 metrics 被分到不同 worker，metrics worker 还没有任何 `sandadmin_http_requests_total` 序列，脚本误报失败。第二次同代码运行完整 PASS，证明是验收脚本启动竞态/抖动，不是本次优雅停机能力失败。

堆栈：脚本顶层 `catch Throwable` 只输出 `FAIL /health/metrics 未导出 HTTP 指标`，未打印 PHP stack；原始证据为 `evidence/graceful-drain.out`、`evidence/graceful-drain.err`、`evidence/graceful-drain-first-fail.log`。建议单独分支修复：初始指标预检改 1 worker、或预热/轮询到 metrics 序列出现后再进入正式演练、或先打 dev ping 再抓取。

## D2：全新 `composer install` 会改动两个已跟踪入口文件（仓库卫生/构建副作用）

实测 `cd server && composer install --no-interaction --prefer-dist` 后，`git status --short` 出现：

```text
 M server/webman
 M server/windows.php
```

diff 是两者各删除 5 行 `support/gssencmode.php` 注入。已在任务克隆中恢复，`main` 未被推送或保留修改。该问题不一定由 PR #194 引入，但会影响「干净 checkout + install 后不污染工作树」的验收；建议单独开分支把骨架覆盖与本地补丁的持久化方式收口。

# 8. 验收结论

- 平滑重载/优雅停机：通过（含 SSE hard cutoff 实测）。
- Redis 断连恢复：通过。
- 性能基准：脚本门禁通过，已取得本机真实数字；但高 QPS 下长尾与传输错误需要作为容量风险记录，不可包装成生产容量承诺。
- 高危路由脱敏：通过。
- HTTP trace 透传：通过。
- task_worker trace_id 机制：通过；业务 HTTP 端到端触发链因 main 当前无真实调用入口，结论限定为机制级。
- 发布级结论：本轮是 PR #194 验收与基准出数，不构成完整生产就绪证明；还需要容量归因、业务库压测、长稳/浸泡与正式回滚演练。

主要证据索引：`evidence/environment.txt`、`evidence/graceful-drain-run2.out`、`evidence/redis-reconnect.out`、`evidence/perf-report.md`、`evidence/perf-result.json`、`evidence/metrics.txt`、`evidence/task-trace-log.txt`、`evidence/real-start.log`、`evidence/real-stop.log`。

=== RUN COMPLETE ===
