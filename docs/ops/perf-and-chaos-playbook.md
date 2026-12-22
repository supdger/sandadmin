# SandAdmin 1.x 压测与故障演练手册

本文是 `tools/perf/` 自动化套件的运行手册。套件服务于 SandAdmin 1.x 发版前第三道关：用可复现数据验证 Webman/Workerman 常驻内存服务在高并发吞吐、平滑 reload、内存稳定性和故障自恢复上的表现。

## 1. 边界与安全前提

- 默认服务地址是 `http://127.0.0.1:8791`；在运行 SandAdmin 的同一台机器上执行，内存采样和 Worker 故障演练才能看到本机进程。
- 只在专用测试环境执行。不要在存有真实账号、真实业务数据或生产 `.env` 的实例上执行。
- 套件不会擅自启动新的 MySQL、PostgreSQL 或 Redis 容器，也不会安装/重置 SandAdmin。数据库、Redis 与 SandAdmin 必须由外部按正常流程先准备好。
- 故障注入只作用于显式传入的容器名或命令。脚本不会猜测生产容器。
- 真实登录压测会走完整验证码、登录和 Cookie 会话链；验证码坐标只从显式传入的专用测试库读取，用于自动化点击答案，不绕过服务端校验。
- `--self-test` 和 `--dry-run` 只验证脚本链路、参数、阈值和报告形状；产生的不是性能实测数据，报告里会明确标注 dry-run。
- 自测临时目录会自动删除。正式运行输出的 `benchmark-result.json`、`chaos-result.json`、`report.json`、`report.md` 是有意保留的审计产物；不再需要时由运维人员按输出去处统一清理。

## 2. 套件组成

| 文件 | 作用 |
| --- | --- |
| `tools/perf/run-benchmark.sh` | 压测矩阵入口：吞吐、登录与鉴权读取、平滑 reload、内存斜率 |
| `tools/perf/run-chaos.sh` | 故障演练入口：数据库、Redis、单 Worker 自恢复 |
| `tools/perf/http-load.php` | PHP/CLI 通用并发 HTTP 压测驱动 |
| `tools/perf/bench-orchestrator.php` | 压测矩阵编排器 |
| `tools/perf/chaos-orchestrator.php` | 故障演练编排器 |
| `tools/perf/generate-report.php` | 统一 JSON + Markdown 报告生成和 PASS/FAIL 门禁 |
| `tests/Perf/` | 报告、阈值、内存斜率、参数校验和 HTTP 驱动自测 |

## 3. 压测场景与默认目标

### 场景 A：健康检查与轻量接口吞吐

覆盖：

- `GET /health/live`
- `GET /health/ready`

默认目标：

| 指标 | 默认目标 |
| --- | ---: |
| QPS | >= 100 |
| P99 延迟 | <= 50 ms |
| 错误率 | = 0 |

### 场景 B：登录、权限树与分页列表并发读取

登录事务包含三步真实请求：创建点选验证码、校验坐标、提交账号密码。服务端仍执行完整验证码和消费票据逻辑。

鉴权读取覆盖：

- `GET /api/admin/v1/auth/me`
- `GET /api/admin/v1/me/menus`
- `GET /api/admin/v1/permission-tree`
- `GET /api/admin/v1/menus/tree`
- `GET /api/admin/v1/users?page=1&page_size=10`

默认目标：

| 场景 | QPS | P99 延迟 | 错误率 |
| --- | ---: | ---: | ---: |
| `auth_login` | >= 1 | <= 2000 ms | 0 |
| `auth_reads` | >= 50 | <= 150 ms | 0 |

登录包含 Argon2id 密码校验，不能按普通读取接口的 QPS 期待；它主要用于观察登录事务延迟和错误率。

### 场景 C：平滑 reload 零中断

在持续鉴权读取流量下执行：

```bash
php start.php reload -g
```

默认目标：

- 传输错误数 = 0
- 5xx 数 = 0
- 错误率 = 0
- reload 命令退出码 = 0
- reload 后 `/health/ready` 回到 200

### 场景 D：常驻内存泄漏检测

连续执行 N 轮鉴权读取；每轮结束后通过 `ps` 读取本机 Webman worker RSS，合计后对「轮次 → RSS KiB」做一元线性回归。

默认目标：

- RSS 斜率 <= 64 KiB/轮
- 错误率 = 0

短快档只能做回归冒烟。发版前容量结论应以 `--full` 或更长 soak 轮为准。

## 4. 准备测试环境

1. 按正常安装流程准备一套专用 SandAdmin，并确认：

   ```bash
   curl http://127.0.0.1:8791/health/live
   curl http://127.0.0.1:8791/health/ready
   ```

2. 准备一个专用管理员账号。不要用生产账号。
3. 准备数据库管理连接 URL，用于读取验证码坐标；口令里有 `@`、`/`、`#` 等字符时必须 URL 编码。

   PostgreSQL 15/17 示例：

   ```bash
   DB_URL='pgsql://postgres:password@127.0.0.1:5432/sand_test'
   DB_TYPE=pgsql   # PostgreSQL 15/17 都是这个类型；版本用 --db-version 标注
   ```

   MySQL 8.4 示例：

   ```bash
   DB_URL='mysql://root:password@127.0.0.1:3306/sand_test'
   DB_TYPE=mysql84
   ```

4. Redis 故障演练需要提前知道测试 Redis 容器名，或准备一对受控停用/恢复命令。

## 5. 快速自测（不需要真实服务）

```bash
tools/perf/run-benchmark.sh --self-test
tools/perf/run-chaos.sh --self-test
php tools/perf/generate-report.php --self-test
server/vendor/bin/phpunit --bootstrap tests/Perf/bootstrap.php tests/Perf
```

预期全部 PASS。自测只证明套件本身工作，不代表 SandAdmin 实测达标。

## 6. 快档实测（目标 60 秒内）

PostgreSQL：

```bash
OUT=server/runtime/perf/$(date -u +%Y%m%dT%H%M%SZ)-pg-quick
mkdir -p "$OUT"

tools/perf/run-benchmark.sh \
  --quick \
  --output="$OUT" \
  --base-url=http://127.0.0.1:8791 \
  --db-type=pgsql \
  --db-version=17 \
  --username=bench_admin \
  --password='专用测试口令' \
  --db-url='pgsql://postgres:password@127.0.0.1:5432/sand_test'

tools/perf/run-chaos.sh \
  --quick \
  --output="$OUT" \
  --base-url=http://127.0.0.1:8791 \
  --db-type=pgsql \
  --db-version=17 \
  --username=bench_admin \
  --password='专用测试口令' \
  --db-url='pgsql://postgres:password@127.0.0.1:5432/sand_test' \
  --redis-container=sand-test-redis
```

MySQL 8.4 只需要改：

```bash
--db-type=mysql84 \
--db-version=8.4 \
--db-url='mysql://root:password@127.0.0.1:3306/sand_test'
```

两次命令使用同一个 `$OUT` 时，第二次报告生成会同时读取 `benchmark-result.json` 与 `chaos-result.json`，得到统一报告。也可以随后手工重生成：

```bash
php tools/perf/generate-report.php --input="$OUT" --db-type=pgsql
```

## 7. 全档与长时间压测

```bash
tools/perf/run-benchmark.sh \
  --full \
  --output="$OUT" \
  --db-type=pgsql \
  --username=bench_admin \
  --password='专用测试口令' \
  --db-url='pgsql://postgres:password@127.0.0.1:5432/sand_test'
```

可调参数：

| 参数 | 快档默认 | 全档默认 | 说明 |
| --- | ---: | ---: | --- |
| `--db-version` | 未标注 | 未标注 | pgsql 填 15/17，mysql84 填 8.4 |
| `--duration` | 2 秒 | 30 秒 | 单场景压测时长 |
| `--concurrency` | 2 | 8 | PHP fork 压测 worker 数 |
| `--rounds` | 3 | 10 | 内存检测轮次 |
| `--recovery-timeout` | 10 秒 | 30 秒 | 故障恢复等待上限 |
| `--hold-ms` | 1200 ms | 3000 ms | Redis 故障保持时长 |

长 soak 示例：

```bash
tools/perf/run-benchmark.sh \
  --full \
  --duration=300 \
  --concurrency=12 \
  --rounds=20 \
  --output="$OUT" \
  --db-type=pgsql \
  --username=bench_admin \
  --password='专用测试口令' \
  --db-url='pgsql://postgres:password@127.0.0.1:5432/sand_test'
```

## 8. 阈值覆盖

阈值用 `--threshold=场景.键=值` 覆盖，可重复。键名前缀决定判断方向：

- `min_`：实测值必须大于等于目标
- `max_`：实测值必须小于等于目标
- `equals_`：实测值必须等于目标

示例：

```bash
tools/perf/run-benchmark.sh \
  --quick \
  --threshold=health_light.min_qps=150 \
  --threshold=health_light.max_p99_ms=30 \
  --threshold=memory_resident.max_memory_slope_kib_per_round=32 \
  --output="$OUT" \
  --db-type=pgsql \
  --username=bench_admin \
  --password='专用测试口令' \
  --db-url='pgsql://postgres:password@127.0.0.1:5432/sand_test'
```

场景名固定为：`health_light`、`auth_login`、`auth_reads`、`smooth_reload`、`memory_resident`。

## 9. 故障演练细节

### 9.1 数据库瞬断/重启

两种方式二选一：

1. `--db-container=容器名`：执行 `docker restart --time 1`。
2. 不传容器、只传 `--db-url`：切断同库其他客户端连接。

通过标准：

- 故障前 `/api/admin/v1/auth/me` 成功；
- 恢复窗口内重新成功；
- 恢复后连续 3 次成功；
- 不出现非受控 5xx 或永久失败。

### 9.2 Redis 瞬断降级与恢复

推荐方式：

```bash
--redis-container=sand-test-redis
```

自定义方式：

```bash
--redis-down-cmd='systemctl --user stop sand-test-redis' \
--redis-up-cmd='systemctl --user start sand-test-redis'
```

通过标准：

- 故障前 `/health/ready` 是 200 ready；
- 故障窗口观察到 `/health/ready` 返回受控 503 `not_ready`；
- 故障窗口 `/health/live` 仍为 200；
- 不出现非受控 5xx；
- 恢复后 `/health/ready` 在超时内回到 200 ready。

如果部署没有启用 Redis，本演练应该判 FAIL 或改用启用 Redis 的测试部署，不能把「没测到」当 PASS。

### 9.3 单 Worker 异常退出

脚本读取本机 `ps` 中的 Webman worker，选择第一个执行 `kill -9`，然后等待 Master 自动拉起新 worker。

通过标准：

- 在恢复超时内观察到新 PID；
- Worker 数恢复；
- `/api/admin/v1/auth/me` 连续 3 次成功；
- 恢复前后用户身份指纹一致。

## 10. 报告判读

`report.json` 是机器可读权威结果，`report.md` 是人工审阅版。重点看：

1. `gate.pass` 与失败清单；
2. 环境规格：数据库类型、端口、PHP、OS、CPU、内存、Worker 数；
3. 每个场景「目标 vs 实测」；
4. `memory_resident.memory_points` 是否持续单调上涨；
5. 故障演练恢复耗时、连续成功次数和降级证据。

PASS 只代表本次环境、本次参数达标。loopback 短压测不能直接外推生产容量。

## 11. 清理检查

自测会自动清理。正式运行后检查：

```bash
ps aux | grep -E 'php -S|sand-perf|start.php' | grep -v grep || true
docker ps --format '{{.Names}}' | grep -E 'sand-perf|sandchaos' || true
ls server/runtime/perf 2>/dev/null || true
```

套件不创建新容器；若看到残留容器，应来自外部准备的测试环境，按环境 owner 的规则处理。临时 `/tmp/sand-perf-*`、`/tmp/sand-reload-load-*` 文件在正常结束后应不存在。
