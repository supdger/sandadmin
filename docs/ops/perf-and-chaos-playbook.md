# SandAdmin 1.x 压测与故障演练手册

本文是 `tools/perf/` 自动化套件的运行手册。套件服务于 SandAdmin 1.x 发版前第三道关：用可复现数据验证 Webman/Workerman 常驻内存服务在高并发吞吐、平滑 reload、内存稳定性和故障自恢复上的表现。

## 1. 边界与安全前提

- 服务地址强制是本机 loopback 的 `http://127.0.0.1:8791`；非 8791 或非 loopback 目标会在发起请求前直接拒绝。压测计划里的每个 path/绝对 URL 也会逐条核验，跳出同主机同端口的目标或重定向一律失败，不能借路径拼接或 host 注入打到别的实例。必须在运行 SandAdmin 的同一台机器上执行，内存采样、Worker 识别和故障演练才能看到本机进程。
- 只在专用测试环境执行。不要在存有真实账号、真实业务数据或生产 `.env` 的实例上执行。
- 实测前必须给隔离实例登记同一个令牌：在 `server/.sand-perf-isolation` 写入令牌，并通过 `SAND_PERF_ISOLATION_TOKEN` 或 `--isolation-token` 传给套件。worker master 必须能从该 `server/` 目录识别出来。
- 数据库连接必须与该实例 `server/.env` 的 DB 目标一致；Docker 故障注入容器必须带 label `sandadmin.perf.instance=<令牌>`，或命名为 `sand-perf-<令牌>-...`。数据库容器必须匹配实例 DB 端口；Redis 容器只要确实服务实例配置中的至少一个 cache/session/lock 受探测角色即可演练。host 网络容器没有端口发布表时，套件会反查监听进程确实属于该容器，无法确认就拒绝。无容器数据库断连只按已核验 Worker 的 socket 连接标记切断本次测试实例自己的数据库会话，不按库名横扫其他客户端。
- 套件不会擅自启动新的 MySQL、PostgreSQL 或 Redis 容器，也不会安装/重置 SandAdmin。数据库、Redis 与 SandAdmin 必须由外部按正常流程先准备好。
- 故障注入只作用于显式传入且通过隔离核验的容器名，动作固定为 Docker `restart/stop/start` 白名单；脚本不会猜测生产容器，也不再执行自定义 shell 命令。
- 真实登录压测会走完整验证码、登录和 Cookie 会话链；验证码坐标只从显式传入的专用测试库读取，用于自动化点击答案，不绕过服务端校验。
- `--self-test` 和 `--dry-run` 只验证脚本链路、参数、阈值和报告形状；产生的不是性能实测数据，报告里会明确标注 dry-run。
- 报告门禁把每条故障演练记录当作证据重新校验：恢复耗时、故障前/恢复后探测和隔离实例身份缺失、类型不对、最终未恢复成功或实例身份不一致时，一律 FAIL，不能靠记录里的 `pass=true` 直接过关。
- 自测临时目录会自动删除。正式运行输出的 `benchmark-result.json`、`chaos-result.json`、`report.json`、`report.md` 是有意保留的审计产物；不再需要时由运维人员按输出去处统一清理。
- 同目录重跑若连一份完整的新结果都没有产出，旧的同类结果和报告会移到 `rejected-时间-进程号/` 归档，避免后续报告误用过期 PASS；归档仍属于审计产物，不按临时文件自动删除。
- 另一侧套件的旧原始结果若已经不是合法 JSON，会先移到 `corrupt-时间-进程号/` 归档再生成当前报告，避免损坏文件让整份报告永远不可重建。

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
| `auth_login` | >= 0.05 | <= 2000 ms | 0 |
| `auth_reads` | >= 50 | <= 150 ms | 0 |

登录包含 Argon2id 密码校验，默认部署还限制验证码创建 10 次/分钟、登录 10 次/分钟；套件默认把登录事务全局限速为 0.12 次/秒。它主要用于观察登录事务延迟和错误率，不能用未限速并发冲击安全端点。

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
- reload 前采样到的 Worker PID 全部被新 PID 替换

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
3. 登记隔离实例令牌（示例用 `ci-test`，实际可换成随机小写令牌）：

   ```bash
   printf '%s\n' ci-test > server/.sand-perf-isolation
   export SAND_PERF_ISOLATION_TOKEN=ci-test
   ```

   `server/.sand-perf-isolation` 是本机隔离标记，不含密钥，但也不能提交进仓库。

4. 准备数据库管理连接 URL，用于读取验证码坐标并核验数据库会话确实属于这套隔离实例；即使复用会话 Cookie 跳过登录压测，也必须提供。口令里有 `@`、`/`、`#` 等字符时必须 URL 编码。口令、连接 URL 和会话 token 只走环境变量，不放进命令行参数，避免被本机其他用户从进程列表看到。

   ```bash
   printf '测试账号口令：'; read -rs SAND_PERF_PASSWORD; echo
   printf '数据库连接 URL：'; read -rs SAND_PERF_DB_URL; echo
   export SAND_PERF_PASSWORD SAND_PERF_DB_URL
   ```

   PostgreSQL 15/17 连接形如 `pgsql://postgres:口令@127.0.0.1:5432/sand_test`；MySQL 8.4 连接形如 `mysql://root:口令@127.0.0.1:3306/sand_test`。URL 必须和 `server/.env` 使用完全相同的主机写法；`.env` 用 `localhost` 时 URL 也写 `localhost`，用 `127.0.0.1` 时 URL 也写 `127.0.0.1`。`localhost` 可能解析到 IPv4 或 IPv6，不能和 `127.0.0.1`、`::1` 混写。

5. Redis 故障演练需要提前知道已登记同一隔离令牌的测试 Redis 容器名。`REDIS_HOST` 也不能混用 `localhost` 与数字地址。容器创建时加 `--label sandadmin.perf.instance=ci-test`，或命名为 `sand-perf-ci-test-redis` 这类 `sand-perf-<令牌>-` 前缀。

## 5. 快速自测（不需要真实服务）

```bash
tools/perf/run-benchmark.sh --self-test
tools/perf/run-chaos.sh --self-test
php tools/perf/generate-report.php --self-test
server/vendor/bin/phpunit tests/Perf --colors=never
```

预期全部 PASS。`server/vendor/bin/phpunit tests/Perf --colors=never` 已接入合并阻断 CI；自测只证明套件本身工作，不代表 SandAdmin 实测达标。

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
  --isolation-token=ci-test

tools/perf/run-chaos.sh \
  --quick \
  --output="$OUT" \
  --base-url=http://127.0.0.1:8791 \
  --db-type=pgsql \
  --db-version=17 \
  --username=bench_admin \
  --isolation-token=ci-test \
  --redis-container=sand-perf-ci-test-redis
```

MySQL 8.4 只需要改：

```bash
--db-type=mysql84 \
--db-version=8.4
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
  --username=bench_admin
```

可调参数：

| 参数 | 快档默认 | 全档默认 | 说明 |
| --- | ---: | ---: | --- |
| `--db-version` | 未标注 | 未标注 | pgsql 填 15/17，mysql84 填 8.4 |
| `--duration` | 2 秒 | 30 秒 | 单场景压测时长 |
| `--concurrency` | 2 | 8 | PHP fork 压测 worker 数 |
| `--rounds` | 3 | 10 | 内存检测轮次 |
| `--login-rate` | 0.12 次/秒 | 0.12 次/秒 | 登录事务全局限速；测试环境调高安全限速后才应调高 |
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
  --username=bench_admin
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
  --username=bench_admin
```

场景名固定为：`health_light`、`auth_login`、`auth_reads`、`smooth_reload`、`memory_resident`。

## 9. 故障演练细节

### 9.1 数据库瞬断/重启

两种方式二选一：

1. `--db-container=容器名`：执行 `docker restart --time 1`。
2. 不传容器、只设置 `SAND_PERF_DB_URL`：切断同库其他客户端连接。

通过标准：

- 故障前 `/api/admin/v1/auth/me` 成功；
- 恢复窗口内重新成功；
- 恢复后连续 3 次成功；
- 不出现非受控 5xx 或永久失败。

### 9.2 Redis 瞬断降级与恢复

推荐方式：

```bash
--redis-container=sand-perf-ci-test-redis
```

只允许容器白名单方式；自定义 shell 停用/恢复命令已禁用，避免误打真实服务或注入任意命令。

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

恢复标记：`recovery-<演练>-<进程号>-<随机号>.json` 会在故障注入前先写入输出目录；只有恢复探测成功后才会删除。恢复失败或进程中断时标记保留，套件返回非零退出码，运维人员可按标记确认待恢复动作。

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
